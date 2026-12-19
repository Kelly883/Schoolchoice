<?php

namespace App\Features\Payments\Services;

use App\Features\Notifications\Services\NotificationService;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Single source of truth for gateway payments.
 *
 * Invariants enforced here (controllers stay thin):
 *  - Amounts are server-derived from the invoice balance; the client may
 *    only request a partial amount up to that balance. NGN only.
 *  - A payment row (status pending, unique reference) exists BEFORE any
 *    gateway call; gateway init failure marks it failed, never orphaned.
 *  - Verify and webhooks share reconcile(): gateway amount, currency and
 *    reference must match the payment exactly before it can succeed.
 *  - Successful is terminal: it can never be downgraded, the invoice is
 *    credited exactly once, and exactly one receipt is issued.
 *  - Money is compared in integer kobo, never floats.
 */
class PaymentService
{
    public const ADMIN_ROLES = ['super_admin', 'school_admin', 'finance_officer'];

    /** Window in which a keyless duplicate initialize reuses the checkout. */
    private const REUSE_WINDOW_MINUTES = 10;

    /**
     * A pending checkout reserves its amount against the invoice balance
     * for this long, so two live checkouts cannot both be created for
     * (and later credit) the full balance. Older pendings stop
     * reserving; if one still settles, reconcile() caps the credit and
     * flags/refunds the excess instead of over-crediting the invoice.
     */
    private const PENDING_RESERVATION_HOURS = 24;

    // ------------------------------------------------------------------
    // Money helpers
    // ------------------------------------------------------------------

    public static function kobo(mixed $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }

    public static function naira(int $kobo): string
    {
        return number_format($kobo / 100, 2, '.', '');
    }

    // ------------------------------------------------------------------
    // Initialize
    // ------------------------------------------------------------------

    /**
     * @return array{payment: Payment, authorization_url: ?string, replayed: bool}
     *
     * @throws PaymentException 403 ownership, 422 amount/invoice state,
     *                          502 gateway initialization failure
     */
    public function initialize(
        User $user,
        string $gateway,
        int $invoiceId,
        mixed $requestedAmount = null,
        ?string $email = null,
        ?string $idempotencyKey = null,
    ): array {
        $invoice = Invoice::with('student')->find($invoiceId);
        if (!$invoice) {
            throw new PaymentException('Invoice not found.', 404);
        }

        // Application-fee invoices are paid by the applicant through
        // the admissions tracking-credential endpoint, never through
        // the generic parent/admin checkout (which would attribute
        // the payment to the wrong payer).
        if (($invoice->kind ?? 'school_fee') === 'application_fee') {
            throw new PaymentException(
                'This is an application-fee invoice; pay it through the admissions application tracking page.',
                422,
            );
        }

        $this->assertCanPay($user, $invoice);

        return $this->initializeInternal($user, null, $gateway, $invoice, $requestedAmount, $email, $idempotencyKey);
    }

    /**
     * Initialize an application-fee checkout for an applicant who has
     * no account yet. The caller (admissions controller) has already
     * authenticated the applicant by tracking credentials. The amount
     * is the full server-derived invoice balance — the client never
     * supplies an amount, and partial fee payments are not accepted.
     * Reconciliation is the shared exactly-once path (verify/webhook).
     *
     * @return array{payment: Payment, authorization_url: ?string, replayed: bool}
     */
    public function initializeForApplication(
        Application $application,
        string $gateway,
        ?string $idempotencyKey = null,
    ): array {
        $invoice = $application->feeInvoice()->first();
        if (!$invoice) {
            throw new PaymentException('No application fee is required for this application.', 422);
        }
        if ($invoice->balanceKobo() <= 0) {
            throw new PaymentException('The application fee has already been paid.', 422);
        }

        // Scope the client key to this application: applicant payments
        // have user_id NULL, so the (user_id, idempotency_key) unique
        // index cannot separate two applicants reusing the same key.
        $scopedKey = ($idempotencyKey !== null && $idempotencyKey !== '')
            ? 'application:' . $application->id . ':' . $idempotencyKey
            : null;

        return $this->initializeInternal(
            null,
            $application,
            $gateway,
            $invoice,
            null,
            $application->applicant_email,
            $scopedKey,
        );
    }

    /**
     * Shared initialize core for parent/admin school-fee payments and
     * applicant application-fee payments ($user null, $application set).
     *
     * @return array{payment: Payment, authorization_url: ?string, replayed: bool}
     */
    private function initializeInternal(
        ?User $user,
        ?Application $application,
        string $gateway,
        Invoice $invoice,
        mixed $requestedAmount,
        ?string $email,
        ?string $idempotencyKey,
    ): array {
        $payerEmail = $email ?: $user?->email;

        // Idempotent replay: same key + same payer returns the original
        // payment/checkout without touching the gateway again.
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = Payment::where('user_id', $user?->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $this->replayExisting(
                    $user,
                    $gateway,
                    $invoice,
                    $existing,
                    $requestedAmount,
                    $payerEmail,
                    $application,
                );
            }
        }

        // Keyless double-submit guard: an identical pending checkout from
        // the same payer moments ago is reused instead of duplicated.
        // Reuse check uses the pre-reservation amount: a keyless
        // double-submit of the same checkout must find the original
        // pending row even though that row now reserves the balance.
        $balanceKobo = $invoice->balanceKobo();
        $amountKobo = $requestedAmount === null ? $balanceKobo : self::kobo($requestedAmount);

        if (($idempotencyKey === null || $idempotencyKey === '')
            && $balanceKobo > 0 && $amountKobo > 0 && $amountKobo <= $balanceKobo) {
            $recent = Payment::where('user_id', $user?->id)
                ->where('invoice_id', $invoice->id)
                ->where('gateway', $gateway)
                ->where('status', 'pending')
                ->where('created_at', '>=', now()->subMinutes(self::REUSE_WINDOW_MINUTES))
                ->latest()
                ->get()
                ->first(fn (Payment $p) => self::kobo($p->amount) === $amountKobo
                    && !empty($p->metadata['authorization_url']));

            if ($recent) {
                // Reuse refreshes the reservation clock: this checkout
                // is demonstrably live, so it keeps reserving balance.
                $recent->update(['reservation_refreshed_at' => now()]);

                return [
                    'payment' => $recent->fresh(),
                    'authorization_url' => $recent->metadata['authorization_url'],
                    'replayed' => true,
                ];
            }
        }

        try {
            $payment = $this->preparePayment(
                $user,
                $gateway,
                $invoice,
                $requestedAmount,
                $payerEmail,
                null,
                $idempotencyKey ?: null,
                $application,
            );
        } catch (QueryException $e) {
            // Concurrent retry with the same Idempotency-Key lost the race
            // against the unique index: replay the winner.
            if ($idempotencyKey) {
                $winner = Payment::where('user_id', $user?->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($winner) {
                    return $this->replayExisting(
                        $user,
                        $gateway,
                        $invoice,
                        $winner,
                        $requestedAmount,
                        $payerEmail,
                        $application,
                    );
                }
            }
            throw $e;
        }

        $url = $this->callGatewayInitialize($payment, (string) $payerEmail);

        return ['payment' => $payment->fresh(), 'authorization_url' => $url, 'replayed' => false];
    }

    /**
     * Idempotency-Key replay/retry of an existing payment row.
     *
     *  - The amount is immutable per key: a retry naming a different
     *    amount is rejected 422. Mutating the amount on retry would
     *    orphan a late success for the superseded reference (its
     *    gateway amount would no longer match the row). A different
     *    amount needs a new Idempotency-Key.
     *  - Pending replay refreshes the reservation clock.
     *  - Replay after a partial payment elsewhere: a pending checkout
     *    larger than the remaining balance is never handed back. It is
     *    capped (superseded on the same row, previous reference kept
     *    resolvable) to the available balance with a fresh gateway
     *    checkout, or rejected when nothing is available.
     *
     * @return array{payment: Payment, authorization_url: ?string, replayed: bool}
     */
    private function replayExisting(
        ?User $user,
        string $gateway,
        Invoice $invoice,
        Payment $existing,
        mixed $requestedAmount,
        ?string $email,
        ?Application $application = null,
    ): array {
        if ($existing->gateway !== $gateway || (int) $existing->invoice_id !== (int) $invoice->id) {
            throw new PaymentException(
                'This Idempotency-Key was already used for a different payment.',
                422,
                $existing,
            );
        }

        if ($requestedAmount !== null
            && self::kobo($requestedAmount) !== self::kobo($existing->amount)) {
            throw new PaymentException(
                'This Idempotency-Key was already used for a payment of NGN '
                . self::naira(self::kobo($existing->amount))
                . '; the amount cannot be changed on retry. Use a new Idempotency-Key for a different amount.',
                422,
                $existing,
            );
        }

        if ($existing->status === 'pending') {
            $balanceKobo = $invoice->fresh()?->balanceKobo() ?? $invoice->balanceKobo();
            if ($balanceKobo <= 0) {
                // Invoice was settled another way since this checkout
                // was created; do not hand the checkout back out.
                throw new PaymentException('This invoice is already fully paid.', 422, $existing);
            }

            if (self::kobo($existing->amount) > $balanceKobo) {
                // Partial payment landed since this checkout was
                // created: cap it to what is still available instead
                // of handing back an over-balance checkout.
                $availableKobo = $balanceKobo - $this->reservedPendingKobo($invoice->id, $existing->id);
                if ($availableKobo <= 0) {
                    throw new PaymentException(
                        'This invoice already has a pending checkout covering the outstanding balance. '
                        . 'Complete or wait for that checkout to expire before starting another.',
                        422,
                        $existing,
                    );
                }
                $payment = $this->preparePayment(
                    $user,
                    $gateway,
                    $invoice,
                    self::naira(min(self::kobo($existing->amount), $availableKobo)),
                    $email,
                    $existing,
                    null,
                    $application,
                );
                $url = $this->callGatewayInitialize($payment, (string) ($email ?: $user?->email));

                return ['payment' => $payment->fresh(), 'authorization_url' => $url, 'replayed' => false];
            }

            $existing->update(['reservation_refreshed_at' => now()]);

            return [
                'payment' => $existing->fresh(),
                'authorization_url' => $existing->metadata['authorization_url'] ?? null,
                'replayed' => true,
            ];
        }

        if ($existing->status !== 'failed') {
            return [
                'payment' => $existing,
                'authorization_url' => $existing->metadata['authorization_url'] ?? null,
                'replayed' => true,
            ];
        }

        // Previous attempt failed at gateway init: retry on the same
        // row with a fresh reference. The amount stays the original
        // (never re-derived from a balance that may have grown via a
        // refund); preparePayment still rejects if it no longer fits
        // the available balance.
        $payment = $this->preparePayment(
            $user,
            $gateway,
            $invoice,
            $requestedAmount ?? $existing->amount,
            $email,
            $existing,
            null,
            $application,
        );
        $url = $this->callGatewayInitialize($payment, (string) ($email ?: $user?->email));

        return ['payment' => $payment->fresh(), 'authorization_url' => $url, 'replayed' => false];
    }

    /**
     * Validate amount against the (locked) invoice balance and persist the
     * pending payment row. No gateway call happens in here.
     */
    private function preparePayment(
        ?User $user,
        string $gateway,
        Invoice $invoice,
        mixed $requestedAmount,
        ?string $email,
        ?Payment $reuse = null,
        ?string $idempotencyKey = null,
        ?Application $application = null,
    ): Payment {
        return DB::transaction(function () use ($user, $gateway, $invoice, $requestedAmount, $email, $reuse, $idempotencyKey, $application) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first() ?? $invoice;
            $balanceKobo = $locked->balanceKobo();

            if ($balanceKobo <= 0) {
                throw new PaymentException('This invoice is already fully paid.', 422);
            }

            // Live pending checkouts reserve balance: a second checkout
            // may only be created for what is not already reserved.
            $reservedKobo = $this->reservedPendingKobo($locked->id, $reuse?->id);
            $availableKobo = $balanceKobo - $reservedKobo;

            if ($availableKobo <= 0) {
                throw new PaymentException(
                    'This invoice already has a pending checkout covering the outstanding balance. '
                    . 'Complete or wait for that checkout to expire before starting another.',
                    422,
                );
            }

            $amountKobo = $requestedAmount === null ? $availableKobo : self::kobo($requestedAmount);

            if ($amountKobo <= 0) {
                throw new PaymentException('Amount must be greater than zero.', 422);
            }

            if ($amountKobo > $availableKobo) {
                throw new PaymentException(
                    'Amount exceeds the available balance of NGN ' . self::naira($availableKobo)
                    . ' (outstanding NGN ' . self::naira($balanceKobo)
                    . ' minus NGN ' . self::naira($reservedKobo) . ' reserved by pending checkouts).',
                    422,
                );
            }

            $attributes = [
                // Null for applicant application-fee payments (no
                // account exists yet); linkage is via the invoice.
                'user_id' => $user?->id,
                'invoice_id' => $locked->id,
                'amount' => self::naira($amountKobo),
                'currency' => 'NGN',
                'gateway' => $gateway,
                'gateway_reference' => $this->newReference($gateway),
                'gateway_response' => null,
                'status' => 'pending',
                'paid_at' => null,
                'verified_at' => null,
                'verified_by' => null,
                // Credited/excess are decided at reconcile time; a
                // fresh or superseded checkout has credited nothing.
                'credited_amount' => null,
                'overpayment_amount' => '0.00',
                'reconciliation_flag' => null,
                // (Re)starting a checkout refreshes its reservation.
                'reservation_refreshed_at' => now(),
                'metadata' => array_filter([
                    'email' => $email ?: $user?->email,
                    'invoice_id' => $locked->id,
                    'application_id' => $application?->id ?? $locked->application_id,
                    'invoice_kind' => $locked->kind ?? 'school_fee',
                ], fn ($v) => $v !== null),
            ];

            if ($reuse) {
                // Keep the superseded gateway reference resolvable: a
                // late webhook/verify for the old reference must still
                // find this payment instead of orphaning money.
                $previous = $reuse->previous_gateway_references ?? [];
                if ($reuse->gateway_reference
                    && $reuse->gateway_reference !== $attributes['gateway_reference']
                    && !in_array($reuse->gateway_reference, $previous, true)) {
                    $previous[] = $reuse->gateway_reference;
                }
                $attributes['previous_gateway_references'] = $previous;
                $reuse->update($attributes);

                return $reuse->fresh();
            }

            $attributes['idempotency_key'] = $idempotencyKey;

            return Payment::create($attributes);
        });
    }

    /**
     * Call the gateway checkout API for an already-persisted payment.
     * Any failure marks the payment failed and raises a clean 502.
     */
    private function callGatewayInitialize(Payment $payment, string $email): string
    {
        $gateway = $payment->gateway;
        $secret = config("services.{$gateway}.secret_key");
        $base = rtrim((string) config("services.{$gateway}.payment_url"), '/');
        $callback = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/') . '/payments/callback';

        try {
            if (!$secret) {
                throw new \RuntimeException('Gateway is not configured.');
            }

            if ($gateway === 'paystack') {
                $response = Http::withToken($secret)
                    ->acceptJson()
                    ->post($base . '/transaction/initialize', [
                        'email' => $email,
                        // Integer kobo: Paystack rejects floats.
                        'amount' => self::kobo($payment->amount),
                        'currency' => 'NGN',
                        'reference' => $payment->gateway_reference,
                        'callback_url' => $callback,
                        'metadata' => array_filter([
                            'invoice_id' => $payment->invoice_id,
                            'payment_id' => $payment->id,
                            'application_id' => $payment->metadata['application_id'] ?? null,
                        ], fn ($v) => $v !== null),
                    ]);

                $data = $response->json('data') ?? [];
                $url = $data['authorization_url'] ?? null;
                $ok = $response->successful() && ($response->json('status') === true) && $url;
                $extra = ['access_code' => $data['access_code'] ?? null];
            } else {
                $response = Http::withToken($secret)
                    ->acceptJson()
                    ->post($base . '/payments', [
                        'tx_ref' => $payment->gateway_reference,
                        'amount' => self::kobo($payment->amount) / 100,
                        'currency' => 'NGN',
                        'redirect_url' => $callback,
                        'customer' => ['email' => $email],
                        'customizations' => [
                            'title' => config('app.name'),
                            'description' => (($payment->metadata['invoice_kind'] ?? null) === 'application_fee')
                                ? 'Application fee payment'
                                : 'School fees payment',
                        ],
                        'meta' => array_filter([
                            'invoice_id' => $payment->invoice_id,
                            'payment_id' => $payment->id,
                            'application_id' => $payment->metadata['application_id'] ?? null,
                        ], fn ($v) => $v !== null),
                    ]);

                $data = $response->json('data') ?? [];
                $url = $data['link'] ?? null;
                $ok = $response->successful() && ($response->json('status') === 'success') && $url;
                $extra = [];
            }

            if (!$ok) {
                throw new \RuntimeException('Gateway rejected the initialization request.');
            }
        } catch (\Throwable $e) {
            $payment->update([
                'status' => 'failed',
                'metadata' => array_merge($payment->metadata ?? [], [
                    'initialize_failed_at' => now()->toIso8601String(),
                ]),
            ]);
            $this->audit('payment.initialize_failed', $payment, $payment->user_id);
            Log::warning('Payment gateway initialization failed', [
                'gateway' => $gateway,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            throw new PaymentException(
                'Payment gateway initialization failed. Please try again.',
                502,
                $payment->fresh(),
            );
        }

        $payment->update([
            'metadata' => array_merge($payment->metadata ?? [], $extra, [
                'authorization_url' => $url,
            ]),
        ]);
        $this->audit('payment.initialized', $payment, $payment->user_id);

        return $url;
    }

    // ------------------------------------------------------------------
    // Verify
    // ------------------------------------------------------------------

    /**
     * @return array{payment: Payment, invoice: ?Invoice, receipt: ?Receipt, mismatch: bool}
     */
    public function verify(User $user, string $gateway, string $reference): array
    {
        $payment = $this->findByReference($gateway, $reference);

        if (!$payment) {
            throw new PaymentException('Payment record not found.', 404);
        }

        if ((int) $payment->user_id !== (int) $user->id && !in_array($user->role, self::ADMIN_ROLES, true)) {
            throw new PaymentException('You do not have permission to verify this payment.', 403);
        }

        return $this->verifyInternal($payment, $reference, $user->id);
    }

    /**
     * Verify an application-fee payment for the tracking-credential
     * authenticated applicant. A reference belonging to any other
     * application/invoice is a 404, never a leak.
     *
     * @return array{payment: Payment, invoice: ?Invoice, receipt: ?Receipt, mismatch: bool}
     */
    public function verifyForApplication(Application $application, string $gateway, string $reference): array
    {
        $payment = $this->findByReference($gateway, $reference);
        $invoice = $application->feeInvoice()->first();

        if (!$payment || !$invoice || (int) $payment->invoice_id !== (int) $invoice->id) {
            throw new PaymentException('Payment record not found.', 404);
        }

        return $this->verifyInternal($payment, $reference, null);
    }

    /** Shared verify core (gateway fetch + exactly-once reconcile). */
    private function verifyInternal(Payment $payment, string $reference, ?int $actorId): array
    {

        // Successful is terminal and truthful as-is. A failed payment is
        // re-checked once against the gateway: if the gateway says the
        // money actually moved, that is flagged for reconciliation
        // (never silently ignored, never auto-credited).
        if ($payment->status === 'successful') {
            // Verifying a reference other than the one that settled
            // this payment may reveal a second (duplicate) charge on
            // a superseded checkout: ask the gateway and reconcile
            // it instead of silently dropping the money.
            if ($reference !== $this->settledReference($payment)) {
                try {
                    $normalized = $this->fetchGatewayStatus($payment, $reference);
                } catch (PaymentException) {
                    return $this->result($payment);
                }
                if ($normalized['outcome'] === 'success') {
                    $outcome = $this->reconcile($payment, $normalized, 'verify', $actorId);

                    return $this->result($outcome['payment'], $outcome['mismatch']);
                }
            }

            return $this->result($payment);
        }

        if ($payment->status === 'failed') {
            try {
                $normalized = $this->fetchGatewayStatus($payment, $reference);
            } catch (PaymentException) {
                return $this->result($payment);
            }
            if ($normalized['outcome'] === 'success') {
                $outcome = $this->reconcile($payment, $normalized, 'verify', $actorId);

                return $this->result($outcome['payment'], true);
            }

            return $this->result($payment);
        }

        // Query the gateway with the reference the client actually
        // paid on: a superseded (previous) reference may have settled
        // even though the current reference has not.
        $normalized = $this->fetchGatewayStatus($payment, $reference);
        $outcome = $this->reconcile($payment, $normalized, 'verify', $actorId);

        return $this->result($outcome['payment'], $outcome['mismatch']);
    }

    /**
     * Ask the gateway for the authoritative transaction state.
     *
     * @return array{outcome: string, amount_kobo: ?int, currency: ?string, reference: ?string, raw: array}
     */
    private function fetchGatewayStatus(Payment $payment, ?string $reference = null): array
    {
        $gateway = $payment->gateway;
        $reference = $reference ?: $payment->gateway_reference;
        $secret = config("services.{$gateway}.secret_key");
        $base = rtrim((string) config("services.{$gateway}.payment_url"), '/');

        try {
            if (!$secret) {
                throw new \RuntimeException('Gateway is not configured.');
            }

            if ($gateway === 'paystack') {
                $response = Http::withToken($secret)
                    ->acceptJson()
                    ->get($base . '/transaction/verify/' . rawurlencode((string) $reference));
            } else {
                $response = Http::withToken($secret)
                    ->acceptJson()
                    ->get($base . '/transactions/verify_by_reference', [
                        'tx_ref' => $reference,
                    ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Payment gateway verification request failed', [
                'gateway' => $gateway,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
            throw new PaymentException('Payment verification is temporarily unavailable.', 502, $payment);
        }

        $data = $response->json('data');

        if (!$response->successful() || !is_array($data)) {
            throw new PaymentException('Payment verification is temporarily unavailable.', 502, $payment);
        }

        return $gateway === 'paystack'
            ? $this->normalizePaystack($data)
            : $this->normalizeFlutterwave($data);
    }

    // ------------------------------------------------------------------
    // Webhooks
    // ------------------------------------------------------------------

    /**
     * Paystack signs the raw body with HMAC-SHA512 using the secret key
     * (there is no separate webhook secret). Fail closed: missing secret
     * or signature is a 401, never a 500.
     *
     * @return int HTTP status to return
     */
    public function handlePaystackWebhook(string $rawBody, ?string $signature): int
    {
        $secret = config('services.paystack.secret_key');

        if (!$secret || !$signature) {
            return 401;
        }

        $computed = hash_hmac('sha512', $rawBody, (string) $secret);
        if (!hash_equals($computed, $signature)) {
            return 401;
        }

        $payload = json_decode($rawBody, true);
        $data = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : [];

        // Refund events settle refunds, never payments: route them to
        // the refund service and ack. Unknown refund events also ack.
        $event = is_array($payload) ? (string) ($payload['event'] ?? '') : '';
        if (str_starts_with($event, 'refund.')) {
            app(RefundService::class)->handlePaystackRefundWebhook($event, $data);

            return 200;
        }

        $reference = $data['reference'] ?? null;

        if (is_string($reference) && $reference !== '') {
            $payment = $this->findByReference('paystack', $reference);
            $normalized = $this->normalizePaystack($data);
            // Only charge.success asserts money moved; other events
            // must not mark a payment successful on their own.
            if (($payload['event'] ?? '') !== 'charge.success' && $normalized['outcome'] === 'success') {
                $normalized['outcome'] = 'pending';
            }

            if ($payment) {
                $this->reconcile($payment, $normalized, 'webhook', null);
            } elseif ($normalized['outcome'] === 'success') {
                // Signed success for a reference we do not know: money
                // may have moved. Flag it; never drop it silently.
                $this->recordReconciliation('paystack', $reference, null, $normalized, 'unknown_reference');
            }
        }

        // Valid signature always 200s (unknown reference, duplicate, or
        // mismatch included) so the gateway does not retry-storm us.
        return 200;
    }

    /**
     * Flutterwave v3 does NOT HMAC the body: it sends the secret hash
     * configured in its dashboard verbatim in the `verif-hash` header.
     * Compare it in constant time against FLUTTERWAVE_WEBHOOK_SECRET_HASH.
     *
     * @return int HTTP status to return
     */
    public function handleFlutterwaveWebhook(array $payload, ?string $verifHash): int
    {
        $expected = config('services.flutterwave.webhook_secret_hash');

        if (!$expected || !$verifHash) {
            return 401;
        }

        if (!hash_equals((string) $expected, $verifHash)) {
            return 401;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        // Refund events settle refunds, never payments. The Flutterwave
        // refund payload shape is handled defensively in RefundService;
        // unrecognised shapes ack 200 without touching state.
        $event = (string) ($payload['event'] ?? '');
        if (str_contains(strtolower($event), 'refund')) {
            app(RefundService::class)->handleFlutterwaveRefundWebhook($event, $data);

            return 200;
        }

        $reference = $data['tx_ref'] ?? null;

        if (is_string($reference) && $reference !== '') {
            $payment = $this->findByReference('flutterwave', $reference);
            $normalized = $this->normalizeFlutterwave($data);
            if (($payload['event'] ?? '') !== 'charge.completed' && $normalized['outcome'] === 'success') {
                $normalized['outcome'] = 'pending';
            }

            if ($payment) {
                $this->reconcile($payment, $normalized, 'webhook', null);
            } elseif ($normalized['outcome'] === 'success') {
                $this->recordReconciliation('flutterwave', $reference, null, $normalized, 'unknown_reference');
            }
        }

        return 200;
    }

    // ------------------------------------------------------------------
    // Reconciliation (shared by verify + webhooks)
    // ------------------------------------------------------------------

    /**
     * @param  array{outcome: string, amount_kobo: ?int, currency: ?string, reference: ?string, raw: array}  $gateway
     * @return array{payment: Payment, mismatch: bool}
     */
    public function reconcile(Payment $payment, array $gateway, string $source, ?int $actorId): array
    {
        $mismatch = false;
        $newlySuccessful = false;

        $updated = GatewayRefundLedger::transact(function () use ($payment, $gateway, $source, $actorId, &$mismatch, &$newlySuccessful) {
            $mismatch = false;
            $newlySuccessful = false;
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first() ?? $payment;

            // Successful never moves again. A gateway success arriving
            // for a failed payment means money may have moved after we
            // gave up on it: flag a reconciliation record for an admin
            // instead of silently dropping it (no auto-credit).
            if ($locked->status === 'successful') {
                if ($gateway['outcome'] === 'success') {
                    $mismatch = $this->handleSecondSuccess($locked, $gateway, $actorId);
                }

                return $locked->fresh();
            }
            if ($locked->status === 'failed') {
                if ($gateway['outcome'] === 'success') {
                    $mismatch = true;
                    $locked->update([
                        'reconciliation_flag' => 'success_for_failed_payment',
                        'gateway_response' => $gateway['raw'],
                    ]);
                    $this->recordReconciliation(
                        $locked->gateway,
                        (string) ($gateway['reference'] ?? $locked->gateway_reference),
                        $locked,
                        $gateway,
                        'success_for_failed_payment',
                    );
                    $this->audit('payment.reconciliation_flagged', $locked, $actorId);
                }

                return $locked->fresh();
            }

            $outcome = $gateway['outcome'];

            if ($outcome === 'pending') {
                $locked->update([
                    'gateway_response' => $gateway['raw'],
                    'metadata' => array_merge($locked->metadata ?? [], [
                        'last_gateway_status' => $gateway['raw']['status'] ?? 'pending',
                        'last_checked_at' => now()->toIso8601String(),
                        'last_checked_via' => $source,
                    ]),
                ]);
                $this->audit('payment.' . $source . '_pending', $locked, $actorId);

                return $locked->fresh();
            }

            if ($outcome === 'failed') {
                // A reference that is not ours must not fail our payment.
                if ($gateway['reference'] !== null
                    && $gateway['reference'] !== $locked->gateway_reference
                    && !in_array($gateway['reference'], $locked->previous_gateway_references ?? [], true)) {
                    $mismatch = true;
                    $this->flagMismatch($locked, $gateway, $source, $actorId);

                    return $locked->fresh();
                }

                $locked->update([
                    'status' => 'failed',
                    'gateway_response' => $gateway['raw'],
                    'verified_at' => now(),
                    'verified_by' => $actorId,
                ]);
                $this->audit('payment.' . $source . '_failed', $locked, $actorId);

                return $locked->fresh();
            }

            // outcome === success: amount, currency and reference must all
            // match the payment exactly, or nothing is credited.
            $expectedKobo = self::kobo($locked->amount);
            $referenceMatches = $gateway['reference'] === null
                || $gateway['reference'] === $locked->gateway_reference
                || in_array($gateway['reference'], $locked->previous_gateway_references ?? [], true);
            $matches = $gateway['amount_kobo'] !== null
                && $gateway['amount_kobo'] === $expectedKobo
                && strtoupper((string) $gateway['currency']) === strtoupper((string) $locked->currency)
                && $referenceMatches;

            if (!$matches) {
                $mismatch = true;
                $this->flagMismatch($locked, $gateway, $source, $actorId);
                // Signed success on a superseded (previous) reference
                // that does not match this checkout (e.g. the capped
                // replay amount differs from the original checkout):
                // money moved on the old checkout. Record a deduped
                // reconciliation for admin credit/refund resolution
                // instead of dropping it as a bare mismatch flag.
                if ($gateway['reference'] !== null
                    && in_array($gateway['reference'], $locked->previous_gateway_references ?? [], true)) {
                    $this->recordReconciliation(
                        $locked->gateway,
                        (string) $gateway['reference'],
                        $locked,
                        $gateway,
                        'superseded_reference_success',
                    );
                    if (empty($locked->reconciliation_flag)) {
                        $locked->update(['reconciliation_flag' => 'superseded_reference_success']);
                    }
                }

                return $locked->fresh();
            }

            $metadata = $locked->metadata ?? [];
            unset($metadata['flagged'], $metadata['mismatch'], $metadata['flagged_at']);
            // Which gateway reference actually settled this payment:
            // a later success on any OTHER reference is a second
            // charge, not a replay of this one.
            $metadata['settled_reference'] = $gateway['reference'] ?? $locked->gateway_reference;

            // Credit is capped at the invoice total. Anything beyond
            // what the invoice still owed (a stale checkout settling
            // after the invoice was paid another way, a second live
            // checkout, or an orphaned payment with no invoice) is an
            // overpayment: flagged on the payment, audited, and an
            // automatic refund request is created for the excess.
            $invoice = $locked->invoice_id
                ? Invoice::whereKey($locked->invoice_id)->lockForUpdate()->first()
                : null;
            $remainingKobo = $invoice ? $invoice->balanceKobo() : 0;
            $creditKobo = min($expectedKobo, $remainingKobo);
            $excessKobo = $expectedKobo - $creditKobo;

            $locked->update([
                'status' => 'successful',
                'paid_at' => now(),
                'verified_at' => now(),
                'verified_by' => $actorId,
                'gateway_response' => $gateway['raw'],
                'metadata' => $metadata,
                // Credited = portion actually applied to the invoice;
                // excess = amount - credited. Refund accounting uses
                // this split so refunding excess never reopens a paid
                // invoice.
                'credited_amount' => self::naira($creditKobo),
                'overpayment_amount' => self::naira($excessKobo),
                'reconciliation_flag' => $excessKobo > 0
                    ? ($invoice ? 'overpayment' : 'orphaned_payment')
                    : ($locked->reconciliation_flag === 'superseded_reference_success'
                        ? 'superseded_reference_success'
                        : null),
            ]);

            if ($invoice && $creditKobo > 0) {
                $paidKobo = self::kobo($invoice->paid_amount ?? 0) + $creditKobo;
                $amountKobo = self::kobo($invoice->amount);
                $fullyPaid = $paidKobo >= $amountKobo;

                $invoice->update([
                    'paid_amount' => self::naira(min($paidKobo, $amountKobo)),
                    // Existing unpaid value in this schema is 'pending'.
                    'status' => $fullyPaid ? 'paid' : 'partial',
                    'paid_at' => $fullyPaid ? ($invoice->paid_at ?? now()) : $invoice->paid_at,
                ]);
            }

            if ($excessKobo > 0) {
                $this->flagOverpayment($locked, $excessKobo, $actorId);
            }

            // Exactly one receipt: unique index on receipts.payment_id
            // backs this firstOrCreate under concurrency.
            Receipt::firstOrCreate(
                ['payment_id' => $locked->id],
                [
                    'receipt_number' => $this->newReceiptNumber(),
                    'amount' => $locked->amount,
                    'issued_at' => now(),
                ],
            );

            $this->audit('payment.' . $source . '_successful', $locked, $actorId);
            $newlySuccessful = true;

            return $locked->fresh();
        });

        // Receipt notification after commit, only on the transition
        // to successful (webhook/verify replays never re-notify; the
        // dedupe key is the second line of defence). Guest payers
        // (application fee) get the receipt by email.
        if ($newlySuccessful) {
            app(NotificationService::class)->paymentReceipt($updated, allowGuestEmail: true);
        }

        return ['payment' => $updated, 'mismatch' => $mismatch];
    }

    /** Gateway reference that settled this payment (legacy: current). */
    private function settledReference(Payment $payment): ?string
    {
        return $payment->metadata['settled_reference'] ?? $payment->gateway_reference;
    }

    /**
     * Signed gateway success for an already-successful payment.
     *
     * A replay of the settling reference is a deduped no-op. A
     * success on any other reference (superseded checkout, or the
     * current checkout after a superseded one settled first) is a
     * SECOND charge: money moved twice. It is never silently
     * dropped — a deduped payment_reconciliation is recorded and an
     * automatic excess refund request is created for the full second
     * amount (payment amount/overpayment grow by that amount,
     * credited amount unchanged, so refund accounting and caps stay
     * exact). Webhook replays dedupe on the reconciliation record.
     * A second success in a foreign currency or without an amount
     * cannot be refunded as NGN: it is flagged for manual handling
     * in the gateway dashboard instead.
     *
     * Must be called inside reconcile()'s transaction (payment row
     * locked), which serializes duplicate deliveries.
     *
     * @param  array{outcome: string, amount_kobo: ?int, currency: ?string, reference: ?string, raw: array}  $gateway
     * @return bool mismatch (true when this was not a plain replay)
     */
    private function handleSecondSuccess(Payment $locked, array $gateway, ?int $actorId): bool
    {
        $reference = $gateway['reference'];
        if ($reference === null || $reference === '' || $reference === $this->settledReference($locked)) {
            return false; // Replay of the settling charge.
        }

        $existing = PaymentReconciliation::where('gateway', $locked->gateway)
            ->where('gateway_reference', $reference)
            ->where('reason', 'superseded_reference_success')
            ->first();
        if ($existing) {
            return true; // Webhook replay: already recorded/refunded.
        }

        $amountKobo = $gateway['amount_kobo'];
        $currencyMatches = strtoupper((string) ($gateway['currency'] ?? ''))
            === strtoupper((string) $locked->currency);

        $record = $this->recordReconciliation(
            $locked->gateway,
            (string) $reference,
            $locked,
            $gateway,
            'superseded_reference_success',
        );

        if ($amountKobo === null || $amountKobo <= 0 || !$currencyMatches) {
            if (empty($locked->reconciliation_flag)) {
                $locked->update(['reconciliation_flag' => 'superseded_reference_success']);
            }
            $this->audit('payment.superseded_reference_success', $locked, $actorId);

            return true;
        }

        $creditedKobo = $locked->creditedKobo();
        $locked->update([
            'amount' => self::naira(self::kobo($locked->amount) + $amountKobo),
            'credited_amount' => self::naira($creditedKobo),
            'overpayment_amount' => self::naira($locked->excessKobo() + $amountKobo),
            'reconciliation_flag' => 'overpayment',
            'metadata' => array_merge($locked->metadata ?? [], [
                'second_success' => [
                    'reference' => $reference,
                    'amount' => self::naira($amountKobo),
                    'reconciliation_id' => $record->id,
                    'recorded_at' => now()->toIso8601String(),
                ],
            ]),
        ]);

        $refund = $this->systemRefund(
            $locked->user_id !== null ? (int) $locked->user_id : null,
            'superseded:' . $locked->gateway . ':' . $reference,
            [
                'payment_id' => $locked->id,
                'invoice_id' => $locked->invoice_id,
                'amount' => self::naira($amountKobo),
                'currency' => $locked->currency ?: 'NGN',
                'reason' => 'Automatic excess refund: a second gateway charge of NGN '
                    . self::naira($amountKobo) . ' succeeded on superseded reference '
                    . $reference . ' after this payment had already settled; returning the duplicate charge.',
                'status' => Refund::STATUS_REQUESTED,
                'gateway' => $locked->gateway,
            ],
        );

        $record->update([
            'status' => 'resolved_refund',
            'payment_id' => $locked->id,
            'refund_id' => $refund->id,
            'resolved_at' => now(),
            'resolution_reason' => 'Automatic excess refund request created for the duplicate charge; '
                . 'approve it through the normal refund flow.',
        ]);
        $this->audit('payment.superseded_reference_success', $locked->fresh(), $actorId);
        $this->audit('payment.overpayment', $locked->fresh(), $actorId);

        return true;
    }

    /**
     * Create a server-initiated refund under a reserved idempotency
     * key (client keys with reserved prefixes are rejected in
     * RefundService, so these cannot be planted). Defence in depth:
     * if a row already exists under the key but for a different
     * payment/amount, it is never adopted — a derived suffixed key
     * is used instead so the excess refund is still created.
     */
    private function systemRefund(?int $requestedBy, string $key, array $attributes): Refund
    {
        $existing = Refund::where('requested_by', $requestedBy)
            ->where('idempotency_key', $key)
            ->first();
        if ($existing) {
            if ((int) $existing->payment_id === (int) $attributes['payment_id']
                && self::kobo($existing->amount) === self::kobo($attributes['amount'])) {
                return $existing;
            }
            $key .= ':sys:' . substr(hash('sha256', $key . '|' . $attributes['payment_id'] . '|' . $attributes['amount']), 0, 16);
        }

        return Refund::firstOrCreate(
            ['requested_by' => $requestedBy, 'idempotency_key' => $key],
            $attributes,
        );
    }

    /** Kobo reserved by live (non-expired) pending checkouts on an invoice. */
    public function reservedPendingKobo(int $invoiceId, ?int $excludePaymentId = null): int
    {
        return (int) Payment::where('invoice_id', $invoiceId)
            ->where('status', 'pending')
            // Reservation clock: refreshed on initialize retry/replay,
            // falling back to creation for legacy rows.
            ->whereRaw(
                'COALESCE(reservation_refreshed_at, created_at) >= ?',
                [now()->subHours(self::PENDING_RESERVATION_HOURS)],
            )
            ->when($excludePaymentId, fn ($q) => $q->whereKeyNot($excludePaymentId))
            ->pluck('amount')
            ->sum(fn ($amount) => self::kobo($amount));
    }

    /**
     * Resolve a gateway reference to its payment, including references
     * superseded by an idempotency-key retry (kept in
     * previous_gateway_references) so late events never orphan money.
     */
    public function findByReference(string $gateway, string $reference): ?Payment
    {
        $payment = Payment::where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->first();
        if ($payment) {
            return $payment;
        }

        // References are [A-Z0-9-] only (see newReference), so a quoted
        // LIKE against the JSON text is exact and portable.
        if (!preg_match('/^[A-Za-z0-9-]+$/', $reference)) {
            return null;
        }
        $column = DB::connection()->getDriverName() === 'pgsql'
            ? 'previous_gateway_references::text'
            : 'previous_gateway_references';

        return Payment::where('gateway', $gateway)
            ->whereRaw("{$column} LIKE ?", ['%"' . $reference . '"%'])
            ->first();
    }

    /**
     * Record a flagged reconciliation for a signed gateway success that
     * could not be credited. Idempotent per (gateway, reference, reason).
     *
     * @param  array{amount_kobo: ?int, currency: ?string, reference: ?string, raw: array}  $gateway
     */
    public function recordReconciliation(
        string $gateway,
        string $reference,
        ?Payment $payment,
        array $gatewayData,
        string $reason,
    ): PaymentReconciliation {
        // Capture payer metadata wherever the gateway payload has it:
        // for an unknown reference this is all an admin has to identify
        // whose money this is.
        $payload = array_filter([
            'gateway' => $gateway,
            'gateway_status' => $gatewayData['raw']['status'] ?? null,
            'reference' => $reference,
            'amount' => $gatewayData['amount_kobo'] === null
                ? null
                : self::naira($gatewayData['amount_kobo']),
            'currency' => $gatewayData['currency'] ?? 'NGN',
            'payer_email' => $gatewayData['payer_email'] ?? null,
            'payer_name' => $gatewayData['payer_name'] ?? null,
            'transaction_id' => $gatewayData['transaction_id'] ?? null,
            'channel' => $gatewayData['channel'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        $record = PaymentReconciliation::firstOrCreate(
            [
                'gateway' => $gateway,
                'gateway_reference' => $reference,
                'reason' => $reason,
            ],
            [
                'payment_id' => $payment?->id,
                'amount' => $gatewayData['amount_kobo'] === null
                    ? null
                    : self::naira($gatewayData['amount_kobo']),
                'currency' => $gatewayData['currency'] ?? 'NGN',
                'status' => 'flagged',
                'payer_email' => $gatewayData['payer_email'] ?? null,
                'payload' => $payload,
            ],
        );

        if (!$record->wasRecentlyCreated) {
            // Duplicate webhook: fill in any payer metadata the first
            // delivery lacked, but never resurrect a resolved record
            // or re-audit it as newly flagged.
            $fill = [];
            if (!$record->payer_email && !empty($payload['payer_email'])) {
                $fill['payer_email'] = $payload['payer_email'];
            }
            $mergedPayload = array_merge($payload, $record->payload ?? []);
            if ($mergedPayload !== ($record->payload ?? [])) {
                $fill['payload'] = $mergedPayload;
            }
            if ($fill) {
                $record->update($fill);
            }

            return $record->fresh();
        }

        $this->auditReconciliation('payment.reconciliation_flagged', $record, null);

        return $record;
    }

    private function auditReconciliation(string $action, PaymentReconciliation $record, ?int $actorId, array $extra = []): void
    {
        try {
            AuditLog::create([
                'user_id' => $actorId,
                'action' => $action,
                'model_type' => PaymentReconciliation::class,
                'model_id' => $record->id,
                'new_values' => array_merge([
                    'gateway' => $record->gateway,
                    'reference' => $record->gateway_reference,
                    'reason' => $record->reason,
                    'payment_id' => $record->payment_id,
                    'amount' => $record->amount === null ? null : self::naira(self::kobo($record->amount)),
                    'status' => $record->status,
                ], $extra),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Reconciliation audit log write failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Admin resolution of a flagged reconciliation record.
     *
     *  - credit: apply the money to an invoice (the linked payment's
     *    invoice, or invoice_id for an unknown reference), respecting
     *    credited_amount/balance; any excess is flagged and an
     *    automatic refund request is created for it.
     *  - refund: record the money as a successful payment with
     *    credited_amount unchanged (all of it excess) and create a
     *    refund request for the full amount, to be approved through
     *    the normal refund flow. The invoice is never touched.
     *  - adjust: refund-out discrepancies only (corrected/duplicate/
     *    unclaimed gateway refunds): accounting adjusts to gateway
     *    truth via RefundService. Credit/refund on such a record is
     *    refused — that money already left, it is not new money in.
     *  - dismiss: reason required; no money moves. A correction/
     *    duplicate linked to an unresolved refund cannot be
     *    dismissed here; resolve it on the refund (accept the
     *    gateway total, or mark failed with proof) so the block
     *    lifts exactly when accounting is truthful.
     *
     * Idempotent by state: resolving an already-resolved record is a
     * 409, never a second credit/refund. Status transitions
     * flagged -> resolved_credit | resolved_refund | resolved_adjusted
     * | resolved_dismissed.
     * Everything runs in one transaction under row locks and is audited.
     *
     * @return array{record: PaymentReconciliation, payment: ?Payment, refund: ?Refund}
     *
     * @throws PaymentException 409 already resolved, 422 invalid action/target
     */
    public function resolveReconciliation(
        User $admin,
        PaymentReconciliation $record,
        string $action,
        ?string $reason = null,
        ?int $invoiceId = null,
        ?int $expectedAmountKobo = null,
        ?string $expectedGatewayStatus = null,
    ): array {
        if (!in_array($action, [
            'credit', 'refund', 'adjust', 'adjust_distinct', 'dismiss',
        ], true)) {
            throw new PaymentException('Unknown reconciliation resolution action.', 422);
        }
        if ($record->reason === 'refund_excess_receivable'
            && $action !== 'dismiss') {
            throw new PaymentException(
                'This record is an excess refund receivable (the gateway refunded more '
                . 'than the payment amount); it cannot be credited, refunded, or '
                . 'adjusted. Recover the excess or write it off, then dismiss the '
                . 'record with a reason.',
                422,
            );
        }
        // Review CAS is server-side, not UI-only: merge/dismiss
        // must carry the amount the admin reviewed, so a gateway
        // correction since then aborts 409 instead of silently
        // closing a different figure. (A record with no amount has
        // nothing to CAS against; an already-resolved record keeps
        // its 409 below.)
        if ($expectedAmountKobo === null
            && $record->amount !== null && $record->status === 'flagged') {
            // Every money-moving/closing resolution (credit, refund,
            // adjust, adjust_distinct, dismiss/merge) must carry the
            // reviewed amount as a CAS guard.
            throw new PaymentException(
                'expected_amount is required to ' . $action . ' a '
                . 'reconciliation record: send the amount reviewed so a '
                . 'gateway correction since then aborts instead of closing '
                . 'a different figure.',
                422,
            );
        }
        if ($action === 'adjust' || $action === 'adjust_distinct') {
            return app(RefundService::class)->adjustRefundReconciliation(
                $admin, $record, $expectedAmountKobo,
                distinct: $action === 'adjust_distinct',
                expectedGatewayStatus: $expectedGatewayStatus,
            );
        }
        if ($action === 'dismiss'
            && !empty($record->payload['possible_duplicate'])) {
            // Merge exit: same money as the accounted entry.
            if (trim((string) $reason) === '') {
                throw new PaymentException(
                    'A reason is required to merge a possible duplicate (confirm why '
                    . 'it is the same money as the accounted entry).',
                    422,
                );
            }

            return app(RefundService::class)->mergePossibleDuplicate(
                $admin, $record, (string) $reason, $expectedAmountKobo,
            );
        }
        $isRefundDiscrepancy = in_array(
            $record->reason,
            RefundService::REFUND_RECONCILIATION_REASONS,
            true,
        );
        if ($isRefundDiscrepancy && in_array($action, ['credit', 'refund'], true)) {
            throw new PaymentException(
                'This record is a gateway refund discrepancy (money already left the gateway), '
                . 'so it cannot be credited or refunded as new money. Adjust accounting to the '
                . 'gateway total (for a possible duplicate, adjust accounts only the delta; '
                . 'dismiss merges it as the same money; adjust_distinct confirms separate '
                . 'money), resolve it on the refund, or dismiss it with a reason.',
                422,
            );
        }
        if ($action === 'dismiss' && trim((string) $reason) === '') {
            throw new PaymentException('A reason is required to dismiss a reconciliation record.', 422);
        }
        $snapshot = [
            'amount' => $expectedAmountKobo
                ?? ($record->amount === null ? null : self::kobo($record->amount)),
            'gateway_status' => $expectedGatewayStatus
                ?? ($record->payload['gateway_status'] ?? null),
        ];
        // One graph-locked money unit (payment -> refunds ->
        // entries -> records -> invoice) with whole-unit
        // deadlock/unique retry; see GatewayRefundLedger::transact.
        $result = GatewayRefundLedger::transact(fn () => $this->resolveReconciliationUnit(
            $admin, $record, $action, $reason, $invoiceId, $snapshot,
        ));
        if (isset($result['error'])) {
            throw $result['error'];
        }

        // A credit resolution may have just issued the receipt for an
        // account payer; dedupe makes this a no-op when the receipt
        // notification already went out at reconcile time.
        if (($result['payment'] ?? null)?->status === 'successful') {
            app(NotificationService::class)->paymentReceipt($result['payment']);
        }

        return $result;
    }

    private function resolveReconciliationUnit(
        User $admin,
        PaymentReconciliation $record,
        string $action,
        ?string $reason,
        ?int $invoiceId,
        array $snapshot,
    ): array {
        return DB::transaction(function () use ($admin, $record, $action, $reason, $invoiceId, $snapshot) {
            $graphPaymentId = PaymentReconciliation::whereKey($record->id)
                ->value('payment_id') ?? $record->payment_id;
            if ($graphPaymentId) {
                app(GatewayRefundLedger::class)
                    ->lockPaymentGraph((int) $graphPaymentId);
            }
            $locked = PaymentReconciliation::whereKey($record->id)->lockForUpdate()->first() ?? $record;

            if ($locked->status !== 'flagged') {
                throw new PaymentException(
                    "This reconciliation record has already been resolved ({$locked->status}).",
                    409,
                );
            }

            if ($action === 'dismiss') {
                // Entry ownership: a conflict/misrouted or invalid
                // record pointing at a sibling's entry may be
                // dismissed as a record, but never dismisses that
                // entry or drops its reservation.
                $dismissEntryId = isset($locked->payload['gateway_refund_id'])
                    ? (string) $locked->payload['gateway_refund_id']
                    : (string) $locked->gateway_reference;
                $dismissEntry = app(GatewayRefundLedger::class)
                    ->entryFor($locked->gateway, $dismissEntryId);
                // Gateway-refused owner: an unclaimed record behind
                // a definitively refused refund's entry on the same
                // payment is not foreign — dismissing it must reach
                // the entry and release its cap, never strand the
                // reservation with no flagged record/exit. Conflict
                // records still never touch a sibling entry.
                $dismissEntryOwner = $dismissEntry?->refund_id
                    ? Refund::find($dismissEntry->refund_id) : null;
                $gatewayRefusedOwner = $dismissEntry !== null
                    && $dismissEntryOwner !== null
                    && $dismissEntryOwner->resolution === 'gateway_refused'
                    && $locked->payment_id !== null
                    && (int) $dismissEntry->payment_id === (int) $locked->payment_id
                    && !str_contains((string) $locked->gateway_reference, ':conflict:');
                $entryIsForeign = $dismissEntry !== null && !$gatewayRefusedOwner && (
                    ($dismissEntry->refund_id !== null
                        && (int) $dismissEntry->refund_id !== (int) ($locked->refund_id ?? 0))
                    || ($dismissEntry->payment_id !== null
                        && $locked->payment_id !== null
                        && (int) $dismissEntry->payment_id !== (int) $locked->payment_id)
                );
                $isInvalidSignal = !empty($locked->payload['invalid_negative_amount']);
                // Snapshot/entry CAS: a racing signal changed the
                // flagged amount/status (record snapshot stale, or
                // entry truth no longer matches the record) — the
                // dismissal must not silently cover the new figure.
                // Re-flag at fresh truth (committed via sentinel)
                // and abort 409; admin re-dismisses knowingly.
                $lockedAmount = $locked->amount === null ? null
                    : self::kobo($locked->amount);
                $snapshotStale = $lockedAmount !== $snapshot['amount']
                    || ($locked->payload['gateway_status'] ?? null)
                        !== $snapshot['gateway_status'];
                $entryTruthKobo = $dismissEntry === null ? null
                    : ($dismissEntry->status === \App\Models\GatewayRefundEntry::STATUS_PENDING
                        ? $dismissEntry->maxPendingKobo()
                        : $dismissEntry->amountKobo());
                $entryStale = !$entryIsForeign && !$isInvalidSignal
                    && $dismissEntry !== null
                    && in_array($locked->reason, [
                        'duplicate_gateway_refund', 'unclaimed_gateway_refund',
                    ], true)
                    && ($lockedAmount !== $entryTruthKobo
                        || (isset($locked->payload['gateway_status'])
                            && $locked->payload['gateway_status'] !== $dismissEntry->status));
                if ($snapshotStale || $entryStale) {
                    if ($dismissEntry !== null && !$entryIsForeign
                        && in_array($locked->reason, [
                            'duplicate_gateway_refund', 'unclaimed_gateway_refund',
                        ], true)) {
                        $locked->update([
                            'amount' => self::naira($entryTruthKobo),
                            'status' => 'flagged',
                            'payload' => array_merge($locked->payload ?? [], [
                                'gateway_status' => $dismissEntry->status,
                                'accounted_amount' => self::naira(
                                    $dismissEntry->accountedKobo()
                                ),
                            ]),
                        ]);
                    }

                    return ['error' => new PaymentException(
                        'This reconciliation record changed while being resolved (a gateway signal may have arrived); review its current amount before dismissing again.',
                        409,
                    )];
                }
                if (in_array($locked->reason, RefundService::REFUND_RECONCILIATION_REASONS, true)
                    && $locked->refund_id
                    && !$entryIsForeign && !$isInvalidSignal) {
                    $linkedRefund = Refund::find($locked->refund_id);
                    if ($linkedRefund
                        && ($linkedRefund->isPostSettlementCorrection()
                            || $linkedRefund->isParkedMismatch())) {
                        throw new PaymentException(
                            'This discrepancy is linked to an unresolved refund mismatch. '
                            . 'Resolve it on the refund (accept the gateway total, or mark '
                            . 'failed with proof) instead of dismissing the record.',
                            422,
                        );
                    }
                }
                $recordCas = PaymentReconciliation::whereKey($locked->id)
                    ->where('status', 'flagged')
                    ->update([
                        'status' => 'resolved_dismissed',
                        'resolved_by' => $admin->id,
                        'resolved_at' => now(),
                        'resolution_reason' => $reason,
                        'updated_at' => now(),
                    ]);
                if ($recordCas !== 1) {
                    throw new PaymentException(
                        'This reconciliation record changed state while being resolved; review it before resolving again.',
                        409,
                    );
                }
                $locked->refresh();
                // Ledger entry dismissal: it stops reserving beyond
                // its accounted part until a processed landing (or
                // amount change) supersedes the dismissal and
                // re-flags the record.
                if (in_array($locked->reason, RefundService::REFUND_RECONCILIATION_REASONS, true)
                    && !$isInvalidSignal) {
                    $ledger = app(GatewayRefundLedger::class);
                    // Only a discrepancy component is dismissed: an
                    // entry already accounted at its full figure
                    // (e.g. the original entry behind a signal
                    // record) keeps its state. Ownership-guarded so
                    // a sibling entry is never touched.
                    $isDiscrepancyComponent = $dismissEntry === null
                        || $dismissEntry->status !== \App\Models\GatewayRefundEntry::STATUS_PROCESSED
                        || $dismissEntry->accountedKobo() !== $dismissEntry->amountKobo();
                    if ($isDiscrepancyComponent) {
                        $ledger->markEntryResolved(
                            $locked->gateway,
                            $dismissEntryId,
                            'dismissed',
                            expectedRefundId: $locked->refund_id
                                ? (int) $locked->refund_id
                                : ($gatewayRefusedOwner
                                    ? (int) $dismissEntry->refund_id : null),
                            expectedPaymentId: $locked->payment_id
                                ? (int) $locked->payment_id : null,
                            allowUnmatched: $locked->refund_id === null
                                && !$gatewayRefusedOwner,
                            expectedAmountKobo: $dismissEntry?->amountKobo(),
                            expectedStatus: $dismissEntry?->status,
                        );
                    }
                    if ($locked->refund_id) {
                        $linked = Refund::find($locked->refund_id);
                        if ($linked) {
                            $ledger->syncRefund($linked);
                        }
                    } elseif ($gatewayRefusedOwner && $dismissEntryOwner) {
                        $ledger->syncRefund($dismissEntryOwner);
                    }
                }
                if ($locked->payment_id) {
                    $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
                    if ($payment && in_array($payment->reconciliation_flag, [
                        'success_for_failed_payment',
                        'superseded_reference_success',
                    ], true)) {
                        $payment->update(['reconciliation_flag' => null]);
                    }
                }
                $this->auditReconciliation('payment.reconciliation_resolved', $locked, $admin->id, [
                    'resolution_action' => 'dismiss',
                    'resolution_reason' => $reason,
                ]);

                return ['record' => $locked->fresh(), 'payment' => null, 'refund' => null];
            }

            // Snapshot CAS for credit/refund too: never move a
            // different amount than the admin adjudicated.
            if (($locked->amount === null ? null : self::kobo($locked->amount))
                !== $snapshot['amount']) {
                return ['error' => new PaymentException(
                    'This reconciliation record changed while being resolved; review its current amount before resolving again.',
                    409,
                )];
            }
            if ($locked->amount === null || self::kobo($locked->amount) <= 0) {
                throw new PaymentException(
                    'This reconciliation record has no amount, so it cannot be credited or refunded. Dismiss it with a reason instead.',
                    422,
                );
            }
            $amountKobo = self::kobo($locked->amount);

            // Foreign-currency money must never be credited or
            // refunded as NGN at face value. It stays flagged until
            // handled in the gateway dashboard, then dismissed with
            // a reason.
            if (strtoupper((string) ($locked->currency ?: 'NGN')) !== 'NGN') {
                throw new PaymentException(
                    'This reconciliation record is in ' . strtoupper((string) $locked->currency)
                    . ', not NGN, so it cannot be credited or refunded as NGN. '
                    . 'Handle it in the gateway dashboard and dismiss the record with a reason.',
                    422,
                );
            }

            // Resolve the payment: linked row, else a row that has
            // since appeared under this reference, else create one
            // recording the money that demonstrably moved.
            $payment = $locked->payment_id
                ? Payment::whereKey($locked->payment_id)->lockForUpdate()->first()
                : null;
            if (!$payment) {
                $found = $this->findByReference($locked->gateway, $locked->gateway_reference);
                $payment = $found
                    ? Payment::whereKey($found->id)->lockForUpdate()->first()
                    : null;
            }

            $targetInvoiceId = $invoiceId ?: $payment?->invoice_id;
            if ($payment && $invoiceId && $payment->invoice_id
                && (int) $payment->invoice_id !== $invoiceId) {
                throw new PaymentException(
                    'invoice_id does not match the invoice on the linked payment.',
                    422,
                );
            }
            if ($action === 'credit' && !$targetInvoiceId) {
                throw new PaymentException(
                    'An invoice_id is required to credit this money: the record is not linked to a payment with an invoice.',
                    422,
                );
            }

            $invoice = $targetInvoiceId
                ? Invoice::whereKey($targetInvoiceId)->lockForUpdate()->first()
                : null;
            if ($action === 'credit' && !$invoice) {
                throw new PaymentException('Invoice not found.', 404);
            }

            if (!$payment) {
                $payment = Payment::create([
                    'user_id' => $this->reconciliationPayerId($admin, $locked, $invoice),
                    'invoice_id' => $invoice?->id,
                    'amount' => '0.00',
                    'currency' => $locked->currency ?: 'NGN',
                    'gateway' => $locked->gateway,
                    'gateway_reference' => $locked->gateway_reference,
                    'gateway_response' => $locked->payload,
                    'status' => 'pending',
                    'metadata' => [
                        'email' => $locked->payer_email,
                        'created_from_reconciliation' => $locked->id,
                    ],
                ]);
                $payment = Payment::whereKey($payment->id)->lockForUpdate()->first();
            }

            // A payment that already succeeded keeps its credited/excess
            // split and this record is additional money on top; a
            // failed/pending/new payment takes the record amount as
            // the amount that actually moved.
            $alreadySuccessful = $payment->status === 'successful';
            $baseAmountKobo = $alreadySuccessful ? self::kobo($payment->amount) : 0;
            $baseCreditedKobo = $alreadySuccessful ? $payment->creditedKobo() : 0;
            $baseExcessKobo = $alreadySuccessful ? $payment->excessKobo() : 0;

            $creditKobo = $action === 'credit' && $invoice
                ? min($amountKobo, $invoice->balanceKobo())
                : 0;
            $excessKobo = $amountKobo - $creditKobo;

            $payment->update([
                'invoice_id' => $invoice?->id ?? $payment->invoice_id,
                'amount' => self::naira($baseAmountKobo + $amountKobo),
                'status' => 'successful',
                'paid_at' => $payment->paid_at ?? now(),
                'verified_at' => now(),
                'verified_by' => $admin->id,
                'credited_amount' => self::naira($baseCreditedKobo + $creditKobo),
                'overpayment_amount' => self::naira($baseExcessKobo + $excessKobo),
                'reconciliation_flag' => ($baseExcessKobo + $excessKobo) > 0
                    ? ($invoice || $payment->invoice_id ? 'overpayment' : 'orphaned_payment')
                    : null,
                'metadata' => array_merge($payment->metadata ?? [], [
                    'settled_reference' => $alreadySuccessful
                        ? ($payment->metadata['settled_reference'] ?? $payment->gateway_reference)
                        : $locked->gateway_reference,
                    'reconciliation_resolution' => [
                        'record_id' => $locked->id,
                        'action' => $action,
                        'resolved_by' => $admin->id,
                        'resolved_at' => now()->toIso8601String(),
                    ],
                ]),
            ]);

            if ($invoice && $creditKobo > 0) {
                $paidKobo = min(
                    self::kobo($invoice->amount),
                    self::kobo($invoice->paid_amount ?? 0) + $creditKobo,
                );
                $fullyPaid = $paidKobo >= self::kobo($invoice->amount);
                $invoice->update([
                    'paid_amount' => self::naira($paidKobo),
                    'status' => $fullyPaid ? 'paid' : 'partial',
                    'paid_at' => $fullyPaid ? ($invoice->paid_at ?? now()) : $invoice->paid_at,
                ]);
            }

            $receipt = Receipt::firstOrCreate(
                ['payment_id' => $payment->id],
                [
                    'receipt_number' => $this->newReceiptNumber(),
                    'amount' => $payment->amount,
                    'issued_at' => now(),
                ],
            );
            if (!$receipt->isVoided() && self::kobo($receipt->amount) !== self::kobo($payment->amount)) {
                $receipt->update(['amount' => $payment->amount]);
            }

            $refund = null;
            if ($action === 'refund') {
                // Cap: other reserved refunds plus this one must fit
                // the (possibly just increased) payment amount.
                $reservedKobo = app(GatewayRefundLedger::class)
                    ->paymentReservedKobo($payment);
                if ($reservedKobo + $amountKobo > self::kobo($payment->amount)) {
                    throw new PaymentException(
                        'Existing refunds already claim this payment; a further refund of NGN '
                        . self::naira($amountKobo) . ' would exceed the payment amount.',
                        422,
                    );
                }
                $refund = $this->systemRefund($admin->id, 'reconciliation:' . $locked->id, [
                    'payment_id' => $payment->id,
                    'invoice_id' => $payment->invoice_id,
                    'amount' => self::naira($amountKobo),
                    'currency' => $locked->currency ?: 'NGN',
                    'reason' => 'Reconciliation refund: gateway success '
                        . $locked->gateway_reference . ' could not be credited ('
                        . $locked->reason . '); returning the money to the payer.'
                        . ($reason ? ' ' . $reason : ''),
                    'status' => Refund::STATUS_REQUESTED,
                    'gateway' => $locked->gateway,
                ],
            );
            } elseif ($excessKobo > 0) {
                // Credit left an excess: flag it and auto-request its
                // refund, exactly like reconcile() overpayment.
                $this->audit('payment.overpayment', $payment->fresh(), $admin->id);
                $refund = $this->systemRefund($payment->user_id, 'reconciliation:' . $locked->id . ':excess', [
                    'payment_id' => $payment->id,
                    'invoice_id' => $payment->invoice_id,
                    'amount' => self::naira($excessKobo),
                    'currency' => $locked->currency ?: 'NGN',
                    'reason' => 'Automatic overpayment refund: reconciled payment exceeded the invoice balance by NGN '
                        . self::naira($excessKobo) . '.',
                    'status' => Refund::STATUS_REQUESTED,
                    'gateway' => $locked->gateway,
                ],
            );
            }

            $locked->update([
                'status' => $action === 'credit' ? 'resolved_credit' : 'resolved_refund',
                'payment_id' => $payment->id,
                'refund_id' => $refund?->id,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
                'resolution_reason' => $reason,
            ]);

            $this->audit('payment.reconciliation_' . $action, $payment->fresh(), $admin->id);
            $this->auditReconciliation('payment.reconciliation_resolved', $locked, $admin->id, [
                'resolution_action' => $action,
                'resolution_reason' => $reason,
                'credited_amount' => self::naira($creditKobo),
                'excess_amount' => self::naira($excessKobo),
                'refund_id' => $refund?->id,
            ]);

            return [
                'record' => $locked->fresh(),
                'payment' => $payment->fresh(),
                'refund' => $refund?->fresh(),
            ];
        });
    }

    /** Best-known payer for a payment created from a reconciliation. */
    private function reconciliationPayerId(User $admin, PaymentReconciliation $record, ?Invoice $invoice): int
    {
        if ($record->payer_email) {
            $payer = User::whereRaw('LOWER(email) = ?', [strtolower($record->payer_email)])->first();
            if ($payer) {
                return $payer->id;
            }
        }
        if ($invoice?->student_id) {
            $parentId = DB::table('students')->where('id', $invoice->student_id)->value('parent_id');
            $userId = $parentId
                ? DB::table('parents')->where('id', $parentId)->value('user_id')
                : null;
            if ($userId) {
                return (int) $userId;
            }
        }

        return $admin->id;
    }

    /**
     * Excess money was taken beyond the invoice total: audit it and
     * auto-create a refund request for the excess (admin approves it
     * through the normal refund flow). Idempotent per payment.
     */
    private function flagOverpayment(Payment $payment, int $excessKobo, ?int $actorId): void
    {
        $this->audit('payment.overpayment', $payment, $actorId);

        $this->systemRefund($payment->user_id, 'overpayment:' . $payment->id, [
            'payment_id' => $payment->id,
            'invoice_id' => $payment->invoice_id,
            'amount' => self::naira($excessKobo),
            'currency' => $payment->currency ?: 'NGN',
            'reason' => 'Automatic overpayment refund: payment exceeded the invoice balance by NGN '
                . self::naira($excessKobo) . '.',
            'status' => Refund::STATUS_REQUESTED,
            'gateway' => $payment->gateway,
        ],
    );
    }

    /**
     * Re-verify one pending payment against the gateway (missed
     * webhook), reconciling with source='refresh' and no actor —
     * the per-payment primitive behind the stale sweep, exposed so
     * RefreshStalePaymentsJob can rotate batches exactly like the
     * refunds job. Returns false without a gateway call when the
     * payment is not pending or its gateway has no configured
     * secret; gateway failures throw (the sweep catches/logs them).
     */
    public function refreshOne(Payment $payment): bool
    {
        $current = $payment->fresh() ?? $payment;
        if ($current->status !== 'pending'
            || !config("services.{$current->gateway}.secret_key")) {
            return false;
        }

        $normalized = $this->fetchGatewayStatus($current);
        $this->reconcile($current, $normalized, 'refresh', null);

        return true;
    }

    /**
     * Scheduler sweep: re-verify stale pending payments (missed
     * webhooks). No-op for gateways without a configured secret;
     * per-payment failures are logged, never fatal to the sweep.
     *
     * $afterId is the rotation cursor (RefreshStalePaymentsJob):
     * only payments with id > $afterId are taken, oldest first, so
     * persistently failing/still-pending payments at the front of
     * the backlog cannot starve newer stale payments sweep after
     * sweep. Gateways without a configured secret are excluded from
     * selection so they cannot consume batch slots.
     */
    public function refreshStalePending(int $limit = 50, int $afterId = 0): int
    {
        $gateways = array_values(array_filter(
            ['paystack', 'flutterwave'],
            fn (string $gateway) => (bool) config("services.{$gateway}.secret_key"),
        ));
        if ($gateways === []) {
            return 0;
        }

        $payments = Payment::where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes(30))
            ->where('created_at', '>=', now()->subDays(7))
            ->whereIn('gateway', $gateways)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $checked = 0;
        foreach ($payments as $payment) {
            try {
                if ($this->refreshOne($payment)) {
                    $checked++;
                }
            } catch (\Throwable $e) {
                Log::warning('Stale payment refresh failed', [
                    'payment_id' => $payment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $checked;
    }

    private function flagMismatch(Payment $payment, array $gateway, string $source, ?int $actorId): void
    {
        $payment->update([
            'gateway_response' => $gateway['raw'],
            'metadata' => array_merge($payment->metadata ?? [], [
                'flagged' => true,
                'flagged_at' => now()->toIso8601String(),
                'mismatch' => [
                    'via' => $source,
                    'expected_amount' => self::naira(self::kobo($payment->amount)),
                    'received_amount' => $gateway['amount_kobo'] === null
                        ? null
                        : self::naira($gateway['amount_kobo']),
                    'expected_currency' => $payment->currency,
                    'received_currency' => $gateway['currency'],
                    'expected_reference' => $payment->gateway_reference,
                    'received_reference' => $gateway['reference'],
                ],
            ]),
        ]);
        // Status deliberately stays pending: a later correct gateway event
        // can still reconcile, but a mismatched one never credits money.
        $this->audit('payment.mismatch', $payment, $actorId);
    }

    // ------------------------------------------------------------------
    // Gateway payload normalization
    // ------------------------------------------------------------------

    private function normalizePaystack(array $data): array
    {
        $status = strtolower((string) ($data['status'] ?? ''));

        return [
            // abandoned/ongoing/pending/processing are not final.
            'outcome' => match ($status) {
                'success' => 'success',
                'failed' => 'failed',
                default => 'pending',
            },
            // Paystack amounts are integer kobo.
            'amount_kobo' => isset($data['amount']) && is_numeric($data['amount'])
                ? (int) $data['amount']
                : null,
            'currency' => $data['currency'] ?? null,
            'reference' => $data['reference'] ?? null,
            // Payer metadata for reconciliation records (unknown
            // references especially): who paid, gateway transaction id.
            'payer_email' => $data['customer']['email'] ?? null,
            'payer_name' => trim(($data['customer']['first_name'] ?? '') . ' ' . ($data['customer']['last_name'] ?? '')) ?: null,
            'transaction_id' => isset($data['id']) ? (string) $data['id'] : null,
            'channel' => $data['channel'] ?? null,
            'raw' => $data,
        ];
    }

    private function normalizeFlutterwave(array $data): array
    {
        $status = strtolower((string) ($data['status'] ?? ''));

        return [
            'outcome' => match ($status) {
                'successful' => 'success',
                'failed' => 'failed',
                default => 'pending',
            },
            // Flutterwave amounts are naira.
            'amount_kobo' => isset($data['amount']) && is_numeric($data['amount'])
                ? self::kobo($data['amount'])
                : null,
            'currency' => $data['currency'] ?? null,
            'reference' => $data['tx_ref'] ?? null,
            'payer_email' => $data['customer']['email'] ?? null,
            'payer_name' => $data['customer']['name'] ?? null,
            'transaction_id' => isset($data['id']) ? (string) $data['id'] : null,
            'channel' => $data['payment_type'] ?? null,
            'raw' => $data,
        ];
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function assertCanPay(User $user, Invoice $invoice): void
    {
        if (in_array($user->role, self::ADMIN_ROLES, true)) {
            return;
        }

        // Parents may only pay invoices belonging to their own children.
        $parentId = $user->parentProfile?->id;
        $studentParentId = $invoice->student?->parent_id;

        if (!$parentId || !$studentParentId || (int) $parentId !== (int) $studentParentId) {
            throw new PaymentException('You do not have permission to pay this invoice.', 403);
        }
    }

    private function result(Payment $payment, bool $mismatch = false): array
    {
        $payment = $payment->fresh(['invoice.student']);

        return [
            'payment' => $payment,
            'invoice' => $payment->invoice,
            'receipt' => $payment->status === 'successful' ? $payment->receipt : null,
            'mismatch' => $mismatch,
        ];
    }

    private function newReference(string $gateway): string
    {
        $prefix = $gateway === 'paystack' ? 'PAY-' : 'FLW-';

        do {
            $reference = $prefix . strtoupper(Str::random(16));
        } while (Payment::where('gateway_reference', $reference)->exists());

        return $reference;
    }

    private function newReceiptNumber(): string
    {
        do {
            $number = 'RCP-' . strtoupper(Str::random(12));
        } while (Receipt::where('receipt_number', $number)->exists());

        return $number;
    }

    /**
     * Audit payment events without secrets or raw gateway payloads.
     * Auditing must never break the payment flow itself.
     */
    private function audit(string $action, Payment $payment, ?int $actorId): void
    {
        try {
            AuditLog::create([
                'user_id' => $actorId,
                'action' => $action,
                'model_type' => Payment::class,
                'model_id' => $payment->id,
                'new_values' => [
                    'gateway' => $payment->gateway,
                    'reference' => $payment->gateway_reference,
                    'amount' => self::naira(self::kobo($payment->amount)),
                    'currency' => $payment->currency,
                    'status' => $payment->status,
                    'invoice_id' => $payment->invoice_id,
                ],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Payment audit log write failed', ['error' => $e->getMessage()]);
        }
    }
}

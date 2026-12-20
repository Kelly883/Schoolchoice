<?php

namespace App\Features\Payments\Services;

use App\Models\AuditLog;
use App\Models\GatewayRefundEntry;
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
 * Gateway refunds: parent request -> admin approve/reject -> gateway ->
 * processed/failed (webhook or refresh poll confirms).
 *
 * Invariants enforced here (controllers stay thin):
 *  - Only successful payments are refundable, full or partial, capped at
 *    payment amount minus refunds in requested/approved/processing/
 *    processed. Pending requests reserve money, so duplicate requests
 *    cannot over-claim. The cap is re-checked under row locks at
 *    approve time.
 *  - Accounting moves exactly once, on the transition into `processed`
 *    inside a transaction locking refund + payment + invoice + receipt:
 *    payments.refunded_amount incremented by the full refund, invoice
 *    paid_amount decremented ONLY by the credited portion (refunds
 *    consume the payment's excess/overpayment first — refunding excess
 *    never reopens a paid invoice), receipt voided on full refund.
 *    Duplicate webhooks/approves/retries cannot double-apply.
 *  - Issuance is a CAS claim: approve/retry atomically move the refund
 *    to `processing` with a claim token (clearing any stale gateway
 *    refund reference) and only the claim holder POSTs to the gateway.
 *    Concurrent approves/retries lose with 409 and never POST. An
 *    unknown gateway outcome keeps the claim; re-issue requires the
 *    claim to be stale plus definitive proof-of-absence.
 *  - The payment stays `successful`; refund progress is tracked in
 *    refunded_amount and derived as partially_refunded/refunded.
 *  - Status machine: requested -> approved (claimed for a gateway call)
 *    -> processing (gateway accepted, unconfirmed) -> processed/failed;
 *    requested -> rejected. processed/rejected are terminal. Retry is
 *    allowed from failed, and from approved only after a gateway check
 *    proves no refund was created (Paystack list-by-transaction), so a
 *    crash mid-approve cannot double-refund.
 *  - Money is compared in integer kobo, never floats.
 */
class RefundService
{
    /** An issuance claim older than this may be reclaimed after proof-of-absence. */
    private const CLAIM_STALE_MINUTES = 10;

    /** Refund-list pages walked for proof-of-absence; beyond this, absence is unproven. */
    private const MAX_REFUND_LIST_PAGES = 100;

    public function __construct(private GatewayRefundLedger $ledger)
    {
    }

    /**
     * Refund issuance gate (config/refunds.php, REFUNDS_ENABLED,
     * default OFF). While disabled, no NEW money can leave: refund
     * creation (parent + admin), approval, and retry/issuance are
     * refused. Truth recording is deliberately NOT gated — webhooks,
     * refresh, reject, mismatch/reconciliation resolution, and
     * read-only views keep working so already-issued refunds stay
     * reconcilable, and system-created excess/overpayment refund
     * requests (PaymentService::systemRefund, records of money
     * already owed back) are still recorded; they just cannot be
     * approved/issued until the gate is enabled.
     */
    public static function refundsEnabled(): bool
    {
        return (bool) config('refunds.enabled', false);
    }

    /** @throws PaymentException 403 when the refund gate is off */
    private function assertRefundsEnabled(): void
    {
        if (!self::refundsEnabled()) {
            throw new PaymentException('Refunds are currently disabled.', 403);
        }
    }

    /**
     * Money-unit transaction: whole-unit deadlock/serialization/
     * unique-race retry with fresh reads (see
     * GatewayRefundLedger::transact for the lock-order contract:
     * payment -> refunds id asc -> entries id asc -> records id
     * asc -> invoice -> receipt).
     */
    private function transact(callable $callback): mixed
    {
        return GatewayRefundLedger::transact($callback);
    }

    /**
     * Lock the payment graph owning a refund, in documented order.
     * Call inside transact() before mutating; re-reads the refund's
     * payment id so a retry never locks a stale graph.
     *
     * @return array{payment: ?Payment, refunds: \Illuminate\Support\Collection<int, Refund>}
     */
    private function lockGraphForRefund(Refund $refund): array
    {
        $paymentId = Refund::whereKey($refund->id)->value('payment_id')
            ?? $refund->payment_id;

        return $this->ledger->lockPaymentGraph(
            $paymentId !== null ? (int) $paymentId : null,
        );
    }

    /**
     * PaymentReconciliation reasons for money OUT of the gateway that
     * local accounting does not (yet) reflect: a post-settlement
     * amount correction, a duplicate gateway refund, an unclaimed
     * gateway refund, a processed signal superseding a failed/
     * marked-failed refund, or a pending/failed signal contradicting
     * a settled refund. While any such record is flagged for a
     * payment, no new refund may be requested, approved, or retried
     * on it: total money out must never grow past the payment amount
     * on top of unaccounted gateway truth. Admin exits: accept the
     * gateway total on the refund (accounting adjusts), adjust the
     * reconciliation record, or dismiss it with a reason/proof.
     */
    public const REFUND_RECONCILIATION_REASONS = [
        'refund_amount_correction',
        'duplicate_gateway_refund',
        'unclaimed_gateway_refund',
        'processed_after_failed',
        'refund_signal_after_processed',
    ];

    // ------------------------------------------------------------------
    // Request (parent) / initiate (admin)
    // ------------------------------------------------------------------

    /**
     * Parent requests a refund on their own successful payment. Another
     * parent's payment is indistinguishable from a missing one (404).
     *
     * @throws PaymentException 404 not own/missing, 422 cap/state
     */
    public function requestByParent(
        User $user,
        int $paymentId,
        mixed $requestedAmount,
        string $reason,
        ?string $idempotencyKey = null,
    ): Refund {
        $this->assertRefundsEnabled();

        return $this->createRequest($user, $paymentId, $requestedAmount, $reason, $idempotencyKey, ownOnly: true);
    }

    /**
     * Admin-initiated refund: creates the same `requested` row
     * (requested_by = admin) under the same caps; approval is a separate
     * explicit step so the audit trail shows both decisions.
     */
    public function initiateByAdmin(
        User $admin,
        int $paymentId,
        mixed $requestedAmount,
        string $reason,
        ?string $idempotencyKey = null,
    ): Refund {
        $this->assertRefundsEnabled();

        return $this->createRequest($admin, $paymentId, $requestedAmount, $reason, $idempotencyKey, ownOnly: false);
    }

    /**
     * Idempotency-key prefixes reserved for server-created refunds
     * (automatic overpayment / reconciliation / superseded-reference
     * excess refunds). Client-supplied keys with these prefixes are
     * rejected so a parent/admin cannot plant a small refund under a
     * predictable system key and swallow the automatic excess refund
     * that firstOrCreate() would otherwise create.
     */
    public const RESERVED_IDEMPOTENCY_PREFIXES = [
        'overpayment:',
        'reconciliation:',
        'superseded:',
        'system:',
    ];

    public static function isReservedIdempotencyKey(?string $key): bool
    {
        if ($key === null || $key === '') {
            return false;
        }
        $lower = strtolower($key);
        foreach (self::RESERVED_IDEMPOTENCY_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function createRequest(
        User $user,
        int $paymentId,
        mixed $requestedAmount,
        string $reason,
        ?string $idempotencyKey,
        bool $ownOnly,
    ): Refund {
        if (self::isReservedIdempotencyKey($idempotencyKey)) {
            throw new PaymentException(
                'This Idempotency-Key prefix is reserved for system-created refunds. Use a different Idempotency-Key.',
                422,
            );
        }

        // Idempotent replay: same key + same requester returns the
        // original refund without reserving money twice.
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = Refund::where('requested_by', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if ((int) $existing->payment_id !== $paymentId) {
                    throw new PaymentException(
                        'This Idempotency-Key was already used for a different refund.',
                        422,
                    );
                }
                if ($requestedAmount !== null
                    && PaymentService::kobo($requestedAmount) !== PaymentService::kobo($existing->amount)) {
                    throw new PaymentException(
                        'This Idempotency-Key was already used for a refund of NGN '
                        . PaymentService::naira(PaymentService::kobo($existing->amount))
                        . '; the amount cannot be changed on retry. Use a new Idempotency-Key for a different amount.',
                        422,
                    );
                }

                return $existing;
            }
        }

        try {
            return $this->transact(function () use ($user, $paymentId, $requestedAmount, $reason, $idempotencyKey, $ownOnly) {
                // Re-check idempotency inside the unit so a
                // unique-race retry replays the winner.
                if ($idempotencyKey !== null && $idempotencyKey !== '') {
                    $winner = Refund::where('requested_by', $user->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();
                    if ($winner && (int) $winner->payment_id === $paymentId) {
                        return $winner;
                    }
                }
                $payment = $this->ledger->lockPaymentGraph($paymentId)['payment'];

                if (!$payment || ($ownOnly && (int) $payment->user_id !== (int) $user->id)) {
                    throw new PaymentException('Payment not found.', 404);
                }

                if ($payment->status !== 'successful') {
                    throw new PaymentException('Only a successful payment can be refunded.', 422);
                }

                $this->assertNoRefundReconciliationBlock($payment);

                $refundableKobo = $this->refundableKobo($payment);
                $amountKobo = $requestedAmount === null
                    ? $refundableKobo
                    : PaymentService::kobo($requestedAmount);

                if ($amountKobo <= 0) {
                    throw new PaymentException(
                        $refundableKobo <= 0
                            ? 'This payment has no refundable balance left.'
                            : 'Refund amount must be greater than zero.',
                        422,
                    );
                }

                if ($amountKobo > $refundableKobo) {
                    throw new PaymentException(
                        'Refund amount exceeds the refundable balance of NGN '
                        . PaymentService::naira($refundableKobo) . '.',
                        422,
                    );
                }

                $refund = Refund::create([
                    'payment_id' => $payment->id,
                    'invoice_id' => $payment->invoice_id,
                    'requested_by' => $user->id,
                    'amount' => PaymentService::naira($amountKobo),
                    'currency' => $payment->currency ?: 'NGN',
                    'reason' => $reason,
                    'status' => Refund::STATUS_REQUESTED,
                    'gateway' => $payment->gateway,
                    'idempotency_key' => $idempotencyKey ?: null,
                ]);

                $this->audit('refund.requested', $refund, $user->id);

                return $refund;
            });
        } catch (QueryException $e) {
            // Concurrent retry with the same Idempotency-Key lost the race
            // against the unique index: replay the winner.
            if ($idempotencyKey) {
                $winner = Refund::where('requested_by', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($winner) {
                    return $winner;
                }
            }
            throw $e;
        }
    }

    /**
     * Payment amount minus every refund reserving money against it
     * (requested/approved/processing/processed), in kobo. A refund
     * with an unresolved gateway amount (pending or parked mismatch)
     * reserves the LARGER of requested/gateway amount, so total money
     * out (processed + reserved) can never exceed the payment amount
     * via a corrected parked figure. Summed in PHP from decimal
     * strings so SQLite float sums can never drift.
     */
    public function refundableKobo(Payment $payment, ?int $excludeRefundId = null): int
    {
        // Ledger reservation: every refund's per-entry reservation
        // plus unmatched / non-reserving-refund entries, so processed
        // + reserved can never exceed the payment amount via a
        // corrected, duplicate, or unmatched gateway entry.
        $reservedKobo = $this->ledger->paymentReservedKobo($payment, $excludeRefundId);

        return max(0, PaymentService::kobo($payment->amount) - $reservedKobo);
    }

    /**
     * Flagged refund-out reconciliation (or an unresolved parked /
     * post-settlement correction on a sibling refund) blocks any new
     * money out on this payment until an admin resolves it. The
     * reservation cap alone is not enough: a downward correction or
     * an unclaimed gateway refund of unknown attribution must not
     * let a fresh refund claim money the gateway may already have
     * sent.
     *
     * @throws PaymentException 422 blocked
     */
    public function assertNoRefundReconciliationBlock(Payment $payment): void
    {
        $flagged = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')
            ->whereIn('reason', self::REFUND_RECONCILIATION_REASONS)
            ->exists();
        $unresolved = Refund::where('payment_id', $payment->id)
            ->get()
            ->contains(fn (Refund $r) => $r->isParkedMismatch()
                || $r->isPostSettlementCorrection());
        // Ledger truth even if a flagged record was lost/dismissed
        // out of band: an unaccounted processed entry, a pending
        // duplicate, or an unmatched non-failed entry blocks new
        // money out until it is accounted or dismissed with proof.
        $ledgerUnresolved = GatewayRefundLedger::tableExists()
            && GatewayRefundEntry::where('payment_id', $payment->id)
                ->whereNull('resolution')
                ->get()
                ->contains(fn (GatewayRefundEntry $e) => (
                    $e->status === GatewayRefundEntry::STATUS_PROCESSED
                        && $e->accountedKobo() !== $e->amountKobo()
                ) || (
                    $e->status === GatewayRefundEntry::STATUS_PENDING
                        && !$e->isOriginal()
                ) || (
                    $e->refund_id === null
                        && $e->status !== GatewayRefundEntry::STATUS_FAILED
                ));

        if ($flagged || $unresolved || $ledgerUnresolved) {
            throw new PaymentException(
                'This payment has an unresolved gateway refund discrepancy (a corrected, '
                . 'duplicate, or unclaimed gateway refund) that an admin must resolve before '
                . 'any further refund can be issued on it.',
                422,
            );
        }
    }

    /**
     * Record (idempotently) a flagged refund-out reconciliation.
     * The unique (gateway, gateway_reference, reason) key dedupes
     * webhook/list replays of the same gateway entry; a still-flagged
     * record is updated to the latest amounts, a resolved record is
     * never resurrected by a replay of the same entry.
     */
    /**
     * A dismissed conflict record is sticky: an identical replay
     * (same amount and gateway status the admin dismissed) never
     * re-flags or re-blocks; a changed amount/status is new truth
     * and re-flags with a fresh dismiss exit.
     */
    private function conflictDismissedIdentical(
        string $gateway,
        string $gatewayReference,
        string $reason,
        int $amountKobo,
        ?string $gatewayStatus,
    ): bool {
        if (!str_contains($gatewayReference, ':conflict:')) {
            return false;
        }
        $record = PaymentReconciliation::where('gateway', $gateway)
            ->where('gateway_reference', $gatewayReference)
            ->where('reason', $reason)
            ->first();

        return $record !== null
            && $record->status === 'resolved_dismissed'
            && PaymentService::kobo($record->amount ?? 0) === $amountKobo
            && ($gatewayStatus === null
                || ($record->payload['gateway_status'] ?? null) === $gatewayStatus);
    }

    /**
     * Flag a gateway signal that may merely re-report money already
     * accounted under a weak (manual / no-id / synthetic) identity:
     * a no-id -> gateway-id or manual -> gateway transition, or a
     * replay whose evidence all changed. No new ledger entry is
     * minted and no full-amount adjust is offered by default: the
     * admin exits are adjust (delta-only against the accounted
     * entry), dismiss (merge: same money, identity adopted), or
     * adjust_distinct (explicit proof it is separate money, full
     * amount). The flagged record blocks further refunds meanwhile.
     */
    private function flagPossibleDuplicate(
        ?Refund $linkedRefund,
        Payment $payment,
        string $gateway,
        ?string $entryId,
        int $amountKobo,
        string $outcome,
        array $raw,
        GatewayRefundEntry $candidate,
        ?int $actorId,
    ): PaymentReconciliation {
        $evidence = $this->ledger->evidenceFromSignal([
            'raw' => $raw, 'entry_id' => $entryId,
            'note_refund_id' => $linkedRefund?->id,
        ], $payment);
        $reference = $entryId !== null && $entryId !== ''
            ? $entryId . ':possible-duplicate:' . $candidate->id
            : 'no-id-possible:' . sha1(json_encode([
                $gateway, (int) $payment->id, (int) $candidate->id,
                $evidence,
            ]));
        $reason = $linkedRefund
            ? 'duplicate_gateway_refund' : 'unclaimed_gateway_refund';
        $payload = [
            'gateway_status' => $outcome === 'processed' ? 'processed' : 'pending',
            'gateway_refund_id' => $entryId,
            'possible_duplicate' => true,
            'possible_duplicate_of_entry_id' => (int) $candidate->id,
            'possible_duplicate_of_refund_id' => $candidate->refund_id !== null
                ? (int) $candidate->refund_id : null,
            'accounted_amount' => PaymentService::naira($candidate->accountedKobo()),
            'delta_amount' => PaymentService::naira(
                $amountKobo - $candidate->accountedKobo()
            ),
            'signal_amount' => PaymentService::naira($amountKobo),
            'identity_evidence' => $evidence,
        ];
        // One record per signal: a suspect-selection change, a
        // pending -> failed -> processed sequence, or a refresh
        // replay must update/re-flag the SAME record, never mint a
        // second possible-duplicate record for the same money.
        $existing = $this->findPossibleDuplicateRecord(
            $payment, $gateway, $entryId, $evidence,
            ['flagged', 'resolved_dismissed'],
        );
        if ($existing !== null
            && (string) $existing->gateway_reference !== $reference) {
            $reference = (string) $existing->gateway_reference;
            $reason = (string) $existing->reason;
        }
        $record = PaymentReconciliation::firstOrCreate(
            [
                'gateway' => $gateway,
                'gateway_reference' => $reference,
                'reason' => $reason,
            ],
            [
                'payment_id' => $payment->id,
                'refund_id' => $linkedRefund?->id,
                'amount' => PaymentService::naira($amountKobo),
                'currency' => $payment->currency ?: 'NGN',
                'status' => 'flagged',
                'payload' => $payload,
            ],
        );
        if (!$record->wasRecentlyCreated) {
            $identical = $record->amount !== null
                && PaymentService::kobo($record->amount) === $amountKobo
                && ($record->payload['gateway_status'] ?? null)
                    === $payload['gateway_status'];
            if ($record->status === 'flagged' || !$identical) {
                $record->update([
                    'payment_id' => $payment->id,
                    'refund_id' => $linkedRefund?->id,
                    'amount' => PaymentService::naira($amountKobo),
                    'status' => 'flagged',
                    'resolved_by' => $record->status === 'flagged'
                        ? $record->resolved_by : null,
                    'resolved_at' => $record->status === 'flagged'
                        ? $record->resolved_at : null,
                    'resolution_reason' => $record->status === 'flagged'
                        ? $record->resolution_reason : null,
                    'payload' => array_merge($record->payload ?? [], $payload),
                ]);
            }
        }
        $auditRefund = $linkedRefund
            ?? ($candidate->refund_id ? Refund::find($candidate->refund_id) : null);
        if ($auditRefund) {
            $this->audit('refund.possible_duplicate_flagged', $auditRefund, $actorId, [
                'reconciliation_id' => $record->id,
                'possible_duplicate_of_entry_id' => (int) $candidate->id,
                'signal_amount' => PaymentService::naira($amountKobo),
                'accounted_amount' => PaymentService::naira($candidate->accountedKobo()),
            ]);
        }

        return $record->fresh();
    }

    /**
     * The possible-duplicate record for one signal on a payment, if
     * any: matched by gateway entry id, or (no-id signal) by exact
     * retained signal evidence. Caller holds the graph lock.
     */
    private function findPossibleDuplicateRecord(
        Payment $payment,
        string $gateway,
        ?string $entryId,
        ?array $evidence = null,
        array $statuses = ['flagged'],
    ): ?PaymentReconciliation {
        return PaymentReconciliation::where('payment_id', $payment->id)
            ->where('gateway', $gateway)
            ->whereIn('status', $statuses)
            ->orderBy('id')->lockForUpdate()->get()
            ->first(function (PaymentReconciliation $record) use ($entryId, $evidence) {
                if (empty($record->payload['possible_duplicate'])) {
                    return false;
                }
                if ($entryId !== null && $entryId !== '') {
                    return isset($record->payload['gateway_refund_id'])
                        && (string) $record->payload['gateway_refund_id'] === $entryId;
                }

                return ($record->payload['gateway_refund_id'] ?? null) === null
                    && $evidence !== null
                    && ($record->payload['identity_evidence'] ?? null) == $evidence;
            });
    }

    /**
     * A failed signal for a flagged possible duplicate reconciles
     * the record instead of minting a failed ledger entry that
     * poisons every exit (adopt-identity would collide with it):
     *  - pending -> failed: no money left for this signal, the
     *    record closes dismissed; a later processed signal
     *    re-flags the same single record with its delta exit;
     *  - processed -> failed: the failed signal contradicts the
     *    processed sighting, so the record stays flagged at the
     *    processed truth (delta/merge/distinct exits unpoisoned)
     *    with the contradiction recorded for the admin.
     * Returns 'closed', 'contradicted', or null (no such record).
     * Caller holds the graph lock.
     */
    private function reconcilePossibleDuplicateFailed(
        Payment $payment,
        string $gateway,
        ?string $entryId,
        ?int $amountKobo,
        array $raw,
        ?int $linkedRefundId = null,
    ): ?string {
        $evidence = $this->ledger->evidenceFromSignal([
            'raw' => $raw, 'entry_id' => $entryId,
            'note_refund_id' => $linkedRefundId,
        ], $payment);
        $record = $this->findPossibleDuplicateRecord(
            $payment, $gateway, $entryId, $evidence,
            ['flagged', 'resolved_dismissed'],
        );
        if ($record === null && ($entryId === null || $entryId === '')) {
            // No-id failed signal whose evidence varied (stamp
            // moved) from the pending flag: match the flagged
            // no-id possible duplicate with the strongest evidence
            // overlap and no distinguishing stable ref/note, so the
            // flag still reconciles instead of stranding pending.
            $best = null;
            $bestScore = 0;
            foreach (PaymentReconciliation::where('payment_id', $payment->id)
                ->where('gateway', $gateway)->where('status', 'flagged')
                ->orderBy('id')->lockForUpdate()->get() as $candidateRecord) {
                if (empty($candidateRecord->payload['possible_duplicate'])
                    || ($candidateRecord->payload['gateway_refund_id'] ?? null) !== null) {
                    continue;
                }
                $stored = is_array($candidateRecord->payload['identity_evidence'] ?? null)
                    ? $candidateRecord->payload['identity_evidence'] : [];
                $distinguishes = false;
                foreach (['stable_refs', 'note_texts'] as $key) {
                    if (($evidence[$key] ?? []) !== []
                        && ($stored[$key] ?? []) !== []
                        && array_intersect($evidence[$key], $stored[$key]) === []) {
                        $distinguishes = true;
                    }
                }
                // Penalized score: distinguishing/cross-pair
                // evidence counts against the match, not just
                // overlap for it.
                $score = $distinguishes ? 0
                    : $this->ledger->evidenceScore($evidence, $stored);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $candidateRecord;
                }
            }
            $record = $best;
        }
        if ($record === null) {
            return null;
        }
        if ($record->status === 'resolved_dismissed'
            && ($record->payload['gateway_status'] ?? null) === 'failed') {
            return 'closed'; // Identical failed replay: already truth.
        }
        if ($record->status !== 'flagged') {
            return null;
        }
        if (($record->payload['gateway_status'] ?? null) === 'processed') {
            $record->update([
                'payload' => array_merge($record->payload ?? [], [
                    'failed_signal_after_processed' => true,
                    'failed_signal_amount' => $amountKobo === null
                        ? null : PaymentService::naira($amountKobo),
                ]),
            ]);

            return 'contradicted';
        }
        $record->update([
            'amount' => $amountKobo === null
                ? $record->amount : PaymentService::naira($amountKobo),
            'status' => 'resolved_dismissed',
            'resolved_at' => now(),
            'resolution_reason' => 'Gateway reported this possible-duplicate '
                . 'refund as failed; no money left for it. The accounted '
                . 'entry it may have duplicated is unchanged.',
            'payload' => array_merge($record->payload ?? [], [
                'gateway_status' => 'failed',
                'signal_amount' => $amountKobo === null
                    ? ($record->payload['signal_amount'] ?? null)
                    : PaymentService::naira($amountKobo),
            ]),
        ]);

        return 'closed';
    }

    /**
     * Total accounted refunds beyond the payment amount are a
     * receivable (gateway refunded more than was paid; the invoice
     * can only reopen to its full amount). Flag the excess so it
     * never vanishes into the invoice floor; the admin exit is
     * dismiss with a reason once recovered or written off. A later
     * correction back within the payment closes it automatically.
     */
    private function flagExcessReceivable(
        Payment $payment,
        ?Refund $refund,
        int $totalRefundedKobo,
        ?int $actorId,
    ): void {
        $excessKobo = $totalRefundedKobo - PaymentService::kobo($payment->amount);
        $reference = 'excess-receivable:payment:' . $payment->id;
        if ($excessKobo <= 0) {
            PaymentReconciliation::where('gateway', $payment->gateway)
                ->where('gateway_reference', $reference)
                ->where('reason', 'refund_excess_receivable')
                ->where('status', 'flagged')
                ->update([
                    'status' => 'resolved_adjusted',
                    'resolved_at' => now(),
                    'resolution_reason' => 'Accounted refund total is back within the payment amount.',
                ]);

            return;
        }
        $payload = [
            'gateway_status' => 'processed',
            'excess_receivable_amount' => PaymentService::naira($excessKobo),
            'refunded_total' => PaymentService::naira($totalRefundedKobo),
            'payment_amount' => PaymentService::naira(
                PaymentService::kobo($payment->amount)
            ),
        ];
        $record = PaymentReconciliation::firstOrCreate(
            [
                'gateway' => $payment->gateway,
                'gateway_reference' => $reference,
                'reason' => 'refund_excess_receivable',
            ],
            [
                'payment_id' => $payment->id,
                'refund_id' => $refund?->id,
                'amount' => PaymentService::naira($excessKobo),
                'currency' => $payment->currency ?: 'NGN',
                'status' => 'flagged',
                'payload' => $payload,
            ],
        );
        if (!$record->wasRecentlyCreated
            && ($record->status === 'flagged'
                || PaymentService::kobo($record->amount ?? 0) !== $excessKobo)) {
            $record->update([
                'payment_id' => $payment->id,
                'refund_id' => $refund?->id,
                'amount' => PaymentService::naira($excessKobo),
                'status' => 'flagged',
                'resolved_by' => $record->status === 'flagged'
                    ? $record->resolved_by : null,
                'resolved_at' => $record->status === 'flagged'
                    ? $record->resolved_at : null,
                'resolution_reason' => $record->status === 'flagged'
                    ? $record->resolution_reason : null,
                'payload' => array_merge($record->payload ?? [], $payload),
            ]);
        }
        if ($refund) {
            $this->audit('refund.excess_receivable_flagged', $refund, $actorId, [
                'reconciliation_id' => $record->id,
                'excess_receivable_amount' => PaymentService::naira($excessKobo),
            ]);
        }
    }

    private function flagRefundReconciliation(
        Refund $refund,
        string $reason,
        string $gatewayReference,
        int $deltaKobo,
        array $payload,
        ?int $actorId,
        bool $reopenResolved = false,
    ): PaymentReconciliation {
        // Ownership: a record reference already owned by another
        // payment is never stolen/re-homed by a foreign signal.
        // Flag a distinct conflict record on THIS payment instead,
        // so the foreign entry/record stay untouched and this
        // payment keeps a dismiss exit for the anomaly.
        $existingRecord = PaymentReconciliation::where('gateway', $refund->gateway)
            ->where('gateway_reference', $gatewayReference)
            ->where('reason', $reason)
            ->first();
        $flagEntry = isset($payload['gateway_refund_id'])
            ? $this->ledger->entryFor(
                $refund->gateway, (string) $payload['gateway_refund_id'],
            ) : null;
        $recordIsForeign = $existingRecord && (
            ($existingRecord->payment_id !== null
                && (int) $existingRecord->payment_id !== (int) $refund->payment_id)
            || ($existingRecord->refund_id !== null
                && (int) $existingRecord->refund_id !== (int) $refund->id
                && !($flagEntry && $flagEntry->refund_id !== null
                    && (int) $flagEntry->refund_id === (int) $refund->id))
        );
        if ($recordIsForeign
            && !str_contains($gatewayReference, ':conflict:')) {
            $gatewayReference .= ':conflict:' . $refund->id;
            $payload['conflicting_payment_id'] = $existingRecord->payment_id !== null
                ? (int) $existingRecord->payment_id : null;
            $payload['conflicting_refund_id'] ??= $existingRecord->refund_id;
        }
        if ($this->conflictDismissedIdentical(
            $refund->gateway, $gatewayReference, $reason, $deltaKobo,
            isset($payload['gateway_status'])
                ? (string) $payload['gateway_status'] : null,
        )) {
            return PaymentReconciliation::where('gateway', $refund->gateway)
                ->where('gateway_reference', $gatewayReference)
                ->where('reason', $reason)->firstOrFail();
        }
        $record = PaymentReconciliation::firstOrCreate(
            [
                'gateway' => $refund->gateway,
                'gateway_reference' => $gatewayReference,
                'reason' => $reason,
            ],
            [
                'payment_id' => $refund->payment_id,
                'refund_id' => $refund->id,
                'amount' => PaymentService::naira($deltaKobo),
                'currency' => $refund->currency ?: 'NGN',
                'status' => 'flagged',
                'payload' => $payload,
            ],
        );

        // An active (unresolved) ledger entry behind this record
        // means the discrepancy is live again — e.g. a failed entry
        // reviving to pending after its record auto-closed — so a
        // resolved record reopens. A dismissed entry never reopens
        // a record on an unchanged replay.
        if (!$record->wasRecentlyCreated && $record->status !== 'flagged'
            && !$reopenResolved
            && !str_contains($gatewayReference, ':conflict:')) {
            $flagEntryId = isset($payload['gateway_refund_id'])
                ? (string) $payload['gateway_refund_id'] : $gatewayReference;
            $flagEntry = $this->ledger->entryFor($refund->gateway, $flagEntryId);
            if ($flagEntry && $flagEntry->resolution === null
                && $flagEntry->status !== GatewayRefundEntry::STATUS_FAILED
                && (($flagEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                        && $flagEntry->accountedKobo() !== $flagEntry->amountKobo())
                    || ($flagEntry->status === GatewayRefundEntry::STATUS_PENDING
                        && !$flagEntry->isOriginal()))) {
                $reopenResolved = true;
            }
        }
        if (!$record->wasRecentlyCreated && $record->status === 'flagged') {
            $record->update([
                'payment_id' => $refund->payment_id,
                'refund_id' => $refund->id,
                'amount' => PaymentService::naira($deltaKobo),
                'payload' => array_merge($record->payload ?? [], $payload),
            ]);
        } elseif (!$record->wasRecentlyCreated && $reopenResolved
            && $record->status !== 'flagged') {
            // A resolved/dismissed entry landed processed (or its
            // processed amount changed): the resolution is
            // superseded and the discrepancy is flagged again —
            // never swallowed by the earlier dismissal.
            $record->update([
                'payment_id' => $refund->payment_id,
                'refund_id' => $refund->id,
                'amount' => PaymentService::naira($deltaKobo),
                'status' => 'flagged',
                'resolved_by' => null,
                'resolved_at' => null,
                'resolution_reason' => null,
                'payload' => array_merge($record->payload ?? [], $payload, [
                    'superseded_resolution' => true,
                ]),
            ]);
            $this->audit('refund.reconciliation_reflagged', $refund, $actorId, [
                'reconciliation_id' => $record->id,
                'reconciliation_reason' => $reason,
                'unaccounted_amount' => PaymentService::naira($deltaKobo),
            ]);
        }
        if ($record->wasRecentlyCreated) {
            $this->audit('refund.reconciliation_flagged', $refund, $actorId, [
                'reconciliation_id' => $record->id,
                'reconciliation_reason' => $reason,
                'unaccounted_amount' => PaymentService::naira($deltaKobo),
            ]);
        }

        return $record->fresh();
    }

    /**
     * Close flagged refund-out records linked to a refund once an
     * admin has accepted the gateway total (resolved_adjusted) or
     * dismissed the discrepancy with proof (resolved_dismissed), so
     * the payment unblocks exactly when accounting is truthful again
     * or an admin has taken responsibility with proof.
     */
    private function resolveRefundReconciliations(
        Refund $refund,
        string $status,
        ?int $actorId,
        ?string $reason,
        bool $onlyProcessedEntries = false,
    ): void {
        $records = PaymentReconciliation::where('refund_id', $refund->id)
            ->where('status', 'flagged')
            ->whereIn('reason', self::REFUND_RECONCILIATION_REASONS)
            ->orderBy('id')
            ->get();
        foreach ($records as $record) {
            // Accepting a processed total must not close a record
            // for a still-pending duplicate entry: that money may
            // yet leave and must stay flagged/blocking.
            if ($onlyProcessedEntries
                && (($record->payload['gateway_status'] ?? 'processed') !== 'processed')) {
                continue;
            }
            // A conflict/misrouted record pointing at a sibling's
            // entry is not closed by resolving this refund: it keeps
            // its own admin exit (dismiss the conflict record) and
            // the sibling entry is never touched here.
            $recordEntryId = isset($record->payload['gateway_refund_id'])
                ? (string) $record->payload['gateway_refund_id']
                : (in_array($record->reason, [
                    'duplicate_gateway_refund', 'unclaimed_gateway_refund',
                    'processed_after_failed',
                ], true) ? (string) $record->gateway_reference : null);
            $recordEntry = $recordEntryId !== null
                ? $this->ledger->entryFor($record->gateway, $recordEntryId)
                : null;
            if ($recordEntry && $recordEntry->refund_id !== null
                && (int) $recordEntry->refund_id !== (int) $refund->id) {
                continue;
            }
            if ($recordEntry && $recordEntry->refund_id === null) {
                // Unmatched money is not accounted by resolving this
                // refund; its record keeps its own adjust/dismiss exit.
                continue;
            }
            // Keep the ledger entry's resolution in step FIRST, then
            // close the record only with a truthful label: adjusted
            // only when the entry is fully accounted, dismissed
            // only when the entry is actually dismissed/failed.
            // Anything else (pending duplicate, unaccounted
            // processed duplicate after accept-original-only, a
            // racing amount change) stays flagged with its exit.
            $entryResolution = $status === 'resolved_adjusted'
                ? 'accepted' : 'dismissed';
            if ($recordEntryId !== null && $recordEntry !== null
                && !($entryResolution === 'accepted'
                    && $recordEntry->accountedKobo() !== $recordEntry->amountKobo())
                && !($entryResolution === 'dismissed'
                    && $recordEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                    && $recordEntry->accountedKobo() === $recordEntry->amountKobo()
                    && !$recordEntry->isDismissed())) {
                $this->ledger->markEntryResolved(
                    $record->gateway,
                    $recordEntryId,
                    $entryResolution,
                    expectedRefundId: (int) $refund->id,
                    expectedPaymentId: (int) $refund->payment_id,
                    allowUnmatched: false,
                );
                $recordEntry = $recordEntry->fresh();
            }
            $closeStatus = $status;
            if ($recordEntry !== null) {
                $fullyAccounted = $recordEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                    && $recordEntry->accountedKobo() === $recordEntry->amountKobo();
                if ($status === 'resolved_adjusted' && !$fullyAccounted) {
                    if ($recordEntry->status === GatewayRefundEntry::STATUS_FAILED
                        || $recordEntry->isDismissed()) {
                        $closeStatus = 'resolved_dismissed';
                    } else {
                        continue;
                    }
                }
                if ($status === 'resolved_dismissed' && $fullyAccounted
                    && !$recordEntry->isDismissed()) {
                    $closeStatus = 'resolved_adjusted';
                } elseif ($status === 'resolved_dismissed'
                    && !$recordEntry->isDismissed()
                    && $recordEntry->status !== GatewayRefundEntry::STATUS_FAILED) {
                    continue;
                }
            }
            $record->update([
                'status' => $closeStatus,
                'resolved_by' => $actorId,
                'resolved_at' => now(),
                'resolution_reason' => $reason,
            ]);
        }
        $this->ledger->markEntriesResolved(
            $refund,
            $status === 'resolved_adjusted' ? 'accepted' : 'dismissed',
            onlyProcessedEntries: $onlyProcessedEntries,
        );
    }

    // ------------------------------------------------------------------
    // Reject
    // ------------------------------------------------------------------

    /** @throws PaymentException 409 wrong state */
    public function reject(User $admin, Refund $refund, string $rejectionReason): Refund
    {
        return $this->transact(function () use ($admin, $refund, $rejectionReason) {
            $graph = $this->lockGraphForRefund($refund);
            $locked = $graph['refunds']->get($refund->id)
                ?? Refund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;

            if ($locked->status !== Refund::STATUS_REQUESTED) {
                throw new PaymentException(
                    "Only a requested refund can be rejected (this one is {$locked->status}).",
                    409,
                );
            }

            $locked->update([
                'status' => Refund::STATUS_REJECTED,
                'rejected_by' => $admin->id,
                'rejected_at' => now(),
                'rejection_reason' => $rejectionReason,
            ]);
            $this->audit('refund.rejected', $locked, $admin->id);

            return $locked->fresh();
        });
    }

    /**
     * Maker-checker: the admin who requested a refund (admin-created
     * refunds carry requested_by = that admin) cannot also approve
     * it or manually confirm/mark it failed — a second finance/admin
     * user must. Parent-requested and system-created (requested_by
     * null) refunds are unaffected: the approver is never the
     * requester there. Rejecting is exempt (no money moves).
     */
    private function assertMakerChecker(User $admin, Refund $refund, string $action): void
    {
        if ($refund->requested_by !== null
            && (int) $refund->requested_by === (int) $admin->id) {
            throw new PaymentException(
                'Maker-checker: you requested this refund, so a different admin/finance user must '
                . $action . ' it.',
                403,
            );
        }
    }

    // ------------------------------------------------------------------
    // Approve / retry (gateway call)
    // ------------------------------------------------------------------

    /**
     * Approve a requested refund and call the gateway. Returns the refund
     * in its truthful state: processing (gateway accepted, unconfirmed,
     * or issuance outcome unknown with the claim held), processed
     * (gateway confirmed synchronously, accounting applied), or failed
     * (gateway refused). Only the CAS claim holder POSTs to the
     * gateway; a concurrent approve/retry loses with 409.
     *
     * @return array{refund: Refund, gateway_error: ?string}
     *
     * @throws PaymentException 409 wrong state / claim lost, 422 cap re-check failed
     */
    public function approve(User $admin, Refund $refund): array
    {
        $this->assertRefundsEnabled();
        $this->assertMakerChecker($admin, $refund, 'approve');

        [$claimed, $claimToken] = $this->transact(function () use ($admin, $refund) {
            $graph = $this->lockGraphForRefund($refund);
            $locked = $graph['refunds']->get($refund->id)
                ?? Refund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;

            if ($locked->status !== Refund::STATUS_REQUESTED) {
                throw new PaymentException(
                    "Only a requested refund can be approved (this one is {$locked->status}).",
                    409,
                );
            }

            $payment = $graph['payment']
                ?? Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
            if (!$payment || $payment->status !== 'successful') {
                throw new PaymentException('Only a successful payment can be refunded.', 422);
            }
            if ($locked->invoice_id) {
                Invoice::whereKey($locked->invoice_id)->lockForUpdate()->first();
            }

            // A correction/duplicate/unclaimed gateway refund flagged
            // after this request was created blocks approval too:
            // money out must not grow on unaccounted gateway truth.
            $this->assertNoRefundReconciliationBlock($payment);

            // Re-check the cap transactionally, excluding this refund's
            // own reservation. The request-time cap already reserves
            // pending money, so this only trips if data changed under us.
            $othersKobo = PaymentService::kobo($payment->amount) - $this->refundableKobo($payment, $locked->id);
            if ($othersKobo + PaymentService::kobo($locked->amount) > PaymentService::kobo($payment->amount)) {
                throw new PaymentException(
                    'Approving this refund would exceed the payment amount. Reject it or reduce other refunds first.',
                    422,
                );
            }

            $locked->update([
                'status' => Refund::STATUS_APPROVED,
                'approved_by' => $admin->id,
                'approved_at' => now(),
                'failure_reason' => null,
            ]);
            $this->audit('refund.approved', $locked, $admin->id);

            // CAS claim approved -> processing: only the winner POSTs.
            $claimToken = $this->claimIssuance($locked, Refund::STATUS_APPROVED, null, $admin->id);

            return [$locked->fresh(), $claimToken];
        });

        return $this->callGateway($claimed, $admin->id, $claimToken);
    }

    /**
     * Re-attempt a failed refund on the same row. From `approved` (a
     * previous attempt's outcome is unknown), from a stale issuance
     * claim in `processing`, and from `failed` — unless the failure
     * was a definitive gateway refusal / never-sent attempt
     * (resolution=gateway_refused, where no gateway refund can
     * exist) — a gateway check must first prove no refund landed
     * (complete refund list for Paystack, no unclaimed/duplicate
     * gateway refund; single-refund poll for Flutterwave), otherwise
     * we refuse rather than risk a double refund. A gateway-reported
     * or admin-marked failure can still process later, so retrying
     * it blind would double-refund. A fresh claim or a
     * gateway-accepted processing refund cannot be retried. The CAS
     * claim guarantees exactly one gateway POST even when two
     * retries race past the proof-of-absence check.
     *
     * @return array{refund: Refund, gateway_error: ?string}
     */
    public function retry(User $admin, Refund $refund): array
    {
        $this->assertRefundsEnabled();

        $current = $refund->fresh() ?? $refund;

        if ($current->isParkedMismatch()) {
            throw new PaymentException(
                'This refund has an unresolved gateway amount mismatch. Resolve the mismatch before retrying.',
                409,
            );
        }

        if ($current->status === Refund::STATUS_APPROVED
            || ($current->status === Refund::STATUS_PROCESSING && $this->claimIsStale($current))) {
            // Reconcile first: if the gateway already has this refund,
            // refresh adopts it and no new gateway refund is created.
            // A stale claim with definitive proof-of-absence is
            // released back to approved by refresh.
            $refreshed = $this->refresh($admin, $current);
            $current = $refreshed['refund'];

            if ($current->status === Refund::STATUS_PROCESSING && $this->claimIsStale($current)
                && $refreshed['gateway_error'] === null) {
                // Refresh proved absence but did not release the claim
                // (defensive; normally it does). Fall through: the CAS
                // below is conditional on this exact stale claim token.
            } elseif ($current->status !== Refund::STATUS_APPROVED) {
                if ($refreshed['gateway_error'] !== null
                    && in_array($current->status, [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING], true)) {
                    throw new PaymentException(
                        'Could not verify with the gateway whether the previous refund attempt '
                        . 'landed, so retry is blocked. Refresh again before retrying. ('
                        . $refreshed['gateway_error'] . ')',
                        409,
                    );
                }

                return ['refund' => $current, 'gateway_error' => $refreshed['gateway_error']];
            }

            if ($refreshed['gateway_error'] !== null) {
                // Proof-of-absence was not definitive (gateway error,
                // truncated refund list, or an unclaimed gateway
                // refund): retrying could double-refund.
                throw new PaymentException(
                    'Could not verify with the gateway whether the previous refund attempt '
                    . 'landed, so retry is blocked. Refresh again before retrying. ('
                    . $refreshed['gateway_error'] . ')',
                    409,
                );
            }

            if ($current->gateway !== 'paystack') {
                throw new PaymentException(
                    'The previous refund attempt has an unknown outcome and this gateway cannot be '
                    . 'checked for an existing refund. Verify in the gateway dashboard before retrying.',
                    409,
                );
            }
            // Paystack refresh proved absence: safe to claim and retry.
        } elseif ($current->status === Refund::STATUS_PROCESSING) {
            throw new PaymentException(
                $current->claim_token
                    ? 'This refund is already being issued to the gateway. Wait for that attempt to settle before retrying.'
                    : 'This refund was accepted by the gateway and is still processing. Refresh its status instead of retrying.',
                409,
            );
        } elseif ($current->status !== Refund::STATUS_FAILED) {
            throw new PaymentException(
                "Only a failed refund can be retried (this one is {$current->status}).",
                409,
            );
        } elseif ($current->resolution !== 'gateway_refused') {
            // Proof-of-absence before re-issue: this failure was
            // gateway-reported, admin-marked, or of unknown
            // provenance — the gateway refund may have landed (or
            // may still land) despite the failed state. Refresh
            // adopts a landed refund (processed/parked/pending) and
            // surfaces duplicate/unclaimed entries as blockers; only
            // a definitive failed match or a complete empty list
            // lets the retry POST.
            $refreshed = $this->refresh(
                $admin,
                $current,
                forceRefundList: $current->gateway === 'paystack',
            );
            $current = $refreshed['refund'];

            if ($current->status !== Refund::STATUS_FAILED) {
                return ['refund' => $current, 'gateway_error' => $refreshed['gateway_error']];
            }
            if ($refreshed['gateway_error'] !== null) {
                throw new PaymentException(
                    'Could not verify with the gateway whether the previous refund attempt '
                    . 'landed, so retry is blocked. Refresh again before retrying. ('
                    . $refreshed['gateway_error'] . ')',
                    409,
                );
            }
            // Definitive proof: gateway confirms this attempt failed
            // and no duplicate/unclaimed refund exists. Safe to claim.
        }

        $expectedStatus = $current->status;
        $expectedClaimToken = $current->claim_token;

        [$claimed, $claimToken] = $this->transact(function () use ($admin, $current, $expectedStatus, $expectedClaimToken) {
            $graph = $this->lockGraphForRefund($current);
            $locked = $graph['refunds']->get($current->id)
                ?? Refund::whereKey($current->id)->lockForUpdate()->first() ?? $current;

            if ($locked->status !== $expectedStatus
                || $locked->claim_token !== $expectedClaimToken
                || !in_array($locked->status, [
                    Refund::STATUS_FAILED,
                    Refund::STATUS_APPROVED,
                    Refund::STATUS_PROCESSING,
                ], true)) {
                throw new PaymentException(
                    "Only a failed refund can be retried (this one is {$locked->status}).",
                    409,
                );
            }
            if ($locked->status === Refund::STATUS_PROCESSING && !$this->claimIsStale($locked)) {
                throw new PaymentException(
                    'This refund is already being issued to the gateway.',
                    409,
                );
            }

            $payment = $graph['payment']
                ?? Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
            if (!$payment || $payment->status !== 'successful') {
                throw new PaymentException('Only a successful payment can be refunded.', 422);
            }
            if ($locked->isParkedMismatch() || $locked->isPostSettlementCorrection()) {
                throw new PaymentException(
                    'This refund has an unresolved gateway amount mismatch. Resolve the mismatch before retrying.',
                    409,
                );
            }
            $this->assertNoRefundReconciliationBlock($payment);

            // A failed refund released its reservation; re-check the
            // cap before reserving again. (Approved/processing refunds
            // already reserve, and refundableKobo excludes this row.)
            if (PaymentService::kobo($locked->amount) > $this->refundableKobo($payment, $locked->id)) {
                throw new PaymentException(
                    'Retrying this refund would exceed the refundable balance of the payment.',
                    422,
                );
            }

            $locked->update([
                'approved_by' => $locked->approved_by ?? $admin->id,
                'approved_at' => $locked->approved_at ?? now(),
            ]);
            $this->audit('refund.retry', $locked, $admin->id);

            $claimToken = $this->claimIssuance($locked, $expectedStatus, $expectedClaimToken, $admin->id);

            return [$locked->fresh(), $claimToken];
        });

        return $this->callGateway($claimed, $admin->id, $claimToken);
    }

    /**
     * Atomic issuance claim: conditional UPDATE from the expected
     * status/claim-token to processing with a fresh claim token.
     * Exactly one concurrent caller wins; losers get 409 and never
     * POST to the gateway. Any stale gateway refund reference /
     * mismatch bookkeeping from a previous attempt is cleared at
     * claim time so it can never be mistaken for this attempt's
     * gateway refund. Must be called inside the caller's transaction
     * (cap re-check + claim commit or roll back together).
     *
     * @throws PaymentException 409 claim lost
     */
    private function claimIssuance(Refund $refund, string $expectedStatus, ?string $expectedClaimToken, ?int $actorId): string
    {
        $claimToken = (string) Str::uuid();

        $query = Refund::whereKey($refund->id)->where('status', $expectedStatus);
        if ($expectedClaimToken !== null) {
            $query->where('claim_token', $expectedClaimToken);
        } else {
            $query->whereNull('claim_token');
        }

        $claimed = $query->update([
            'status' => Refund::STATUS_PROCESSING,
            'claim_token' => $claimToken,
            'claim_claimed_at' => now(),
            'attempts' => DB::raw('attempts + 1'),
            'gateway_refund_reference' => null,
            'gateway_amount' => null,
            'gateway_processed_confirmed_at' => null,
            'resolution' => null,
            'credited_amount' => null,
            'failure_reason' => null,
        ]);

        if ($claimed !== 1) {
            throw new PaymentException(
                'This refund is already being issued to the gateway by another request.',
                409,
            );
        }

        $refund->refresh();
        // Previous attempts' entries stay in the ledger as audit;
        // the derived scalar re-syncs from them (failed/dismissed
        // entries restate nothing).
        $this->ledger->syncRefund($refund);
        $refund->refresh();
        $this->audit('refund.issuance_claimed', $refund, $actorId);

        return $claimToken;
    }

    private function claimIsStale(Refund $refund): bool
    {
        return $refund->claim_token !== null
            && $refund->claim_claimed_at !== null
            && $refund->claim_claimed_at->lt(now()->subMinutes(self::CLAIM_STALE_MINUTES));
    }

    /**
     * Call the gateway for a CAS-claimed refund (processing + claim
     * token) and apply the outcome. The HTTP call happens outside any
     * DB transaction; only the claim holder ever reaches this POST.
     *
     * @return array{refund: Refund, gateway_error: ?string}
     */
    private function callGateway(Refund $refund, ?int $actorId, ?string $claimToken = null): array
    {
        $payment = $refund->payment()->first();
        $gateway = $refund->gateway;
        $secret = config("services.{$gateway}.secret_key");
        $base = rtrim((string) config("services.{$gateway}.payment_url"), '/');
        $amountKobo = PaymentService::kobo($refund->amount);

        if (!$payment || !$secret || !$base) {
            return $this->gatewayFailed($refund, 'Payment gateway is not configured.', $actorId, $claimToken);
        }

        if ($gateway === 'flutterwave') {
            $transactionId = $this->flutterwaveTransactionId($payment);
            if ($transactionId === null) {
                // The Flutterwave numeric transaction id is only present
                // in the stored gateway payload from verify/webhook.
                // Without it the refund API cannot be addressed; fail
                // honestly instead of guessing.
                return $this->gatewayFailed(
                    $refund,
                    'Flutterwave transaction id was not stored for this payment, so the refund '
                    . 'cannot be issued via the API. Issue it from the Flutterwave dashboard.',
                    $actorId,
                    $claimToken,
                );
            }
        }

        try {
            if ($gateway === 'paystack') {
                $response = Http::withToken($secret)
                    ->acceptJson()
                    ->post($base . '/refund', [
                        'transaction' => $payment->gateway_reference,
                        // Integer kobo: Paystack rejects floats.
                        'amount' => $amountKobo,
                        'merchant_note' => 'Refund #' . $refund->id . ': ' . mb_substr($refund->reason, 0, 180),
                    ]);
            } else {
                $response = Http::withToken($secret)
                    ->acceptJson()
                    ->post($base . '/transactions/' . rawurlencode((string) $transactionId) . '/refund', [
                        // Flutterwave amounts are naira (major units).
                        'amount' => $amountKobo / 100,
                    ]);
            }
        } catch (\Throwable $e) {
            // Unknown outcome: the gateway may have accepted. Stay in
            // `processing` WITH the claim held, so no retry can POST
            // again until the claim is stale and proof-of-absence is
            // definitive.
            Log::warning('Refund gateway request failed', [
                'gateway' => $gateway,
                'refund_id' => $refund->id,
                'error' => $e->getMessage(),
            ]);
            Refund::whereKey($refund->id)
                ->where('claim_token', $claimToken)
                ->update([
                    'failure_reason' => 'Gateway request failed before a response was received; '
                        . 'the outcome is unknown. Refresh the status before retrying.',
                ]);
            $this->audit('refund.gateway_unknown', $refund->fresh(), $actorId);

            return [
                'refund' => $refund->fresh(),
                'gateway_error' => 'The gateway did not respond. The refund outcome is unknown — refresh its status before retrying.',
            ];
        }

        $envelopeOk = $gateway === 'paystack'
            ? $response->json('status') === true
            : $response->json('status') === 'success';
        $data = $response->json('data');

        if (!$response->successful() || !$envelopeOk || !is_array($data)) {
            $message = $response->json('message');
            $reason = is_string($message) && $message !== ''
                ? 'Gateway refused the refund: ' . mb_substr($message, 0, 300)
                : 'Gateway refused the refund (HTTP ' . $response->status() . ').';

            return $this->gatewayFailed($refund, $reason, $actorId, $claimToken);
        }

        $normalized = $this->normalizeGatewayRefund($gateway, $data);

        return $this->applyGatewayOutcome($refund, $normalized, $actorId, 'gateway', $claimToken);
    }

    /**
     * @param  bool  $definitive  true when no gateway refund can exist
     *                            (never sent: gateway unconfigured / no
     *                            transaction id; or the gateway
     *                            explicitly refused creation). Retry
     *                            of a definitive failure needs no
     *                            proof-of-absence. A gateway-REPORTED
     *                            failure is not definitive: that entry
     *                            may still process later.
     * @return array{refund: Refund, gateway_error: ?string}
     */
    private function gatewayFailed(Refund $refund, string $reason, ?int $actorId, ?string $claimToken = null, bool $definitive = true): array
    {
        $failed = $this->applyFailed($refund, $reason, $actorId, 'gateway', $claimToken, $definitive);

        return ['refund' => $failed, 'gateway_error' => $reason];
    }

    private function flutterwaveTransactionId(Payment $payment): int|string|null
    {
        $raw = $payment->gateway_response ?? [];
        $id = $raw['id'] ?? $raw['tx_id'] ?? ($payment->metadata['flutterwave_transaction_id'] ?? null);

        return is_numeric($id) ? $id : null;
    }

    // ------------------------------------------------------------------
    // Refresh (poll gateway)
    // ------------------------------------------------------------------

    /**
     * A refresh poll that successfully learns the refund failed is
     * not a gateway error: the refund's truthful failed state is the
     * result (and, for retry, definitive proof for that entry).
     *
     * @param  array{refund: Refund, gateway_error: ?string}  $result
     * @return array{refund: Refund, gateway_error: ?string}
     */
    private function normalizeRefreshResult(array $result): array
    {
        if ($result['refund']->status === Refund::STATUS_FAILED
            && $result['gateway_error'] === 'The gateway reported this refund as failed.') {
            $result['gateway_error'] = null;
        }

        return $result;
    }

    /**
     * Poll the gateway for a refund whose outcome is unconfirmed.
     * Terminal/requested/rejected refunds are returned as-is with no
     * gateway call. Paystack: GET /refund/{id}, or list refunds for the
     * transaction when no refund id was stored (crash recovery) or
     * $forceRefundList is set (retry proof-of-absence must see
     * duplicate/unclaimed entries, not just the stored entry).
     * Flutterwave: GET /refunds/{id} when a refund id was stored;
     * without one there is nothing addressable to poll.
     *
     * @return array{refund: Refund, gateway_error: ?string}
     */
    /**
     * Flagged pending possible-duplicate record hanging off this
     * refund (linked to it, or suspecting its accounted entry), if
     * any. Its gateway truth can still move (pending -> failed
     * closes it truthfully, pending -> processed re-flags at the
     * processed delta), so the refund's own refresh must poll for
     * it even when the refund itself is already processed.
     */
    private function pendingPossibleDuplicateForRefund(Refund $refund): ?PaymentReconciliation
    {
        return PaymentReconciliation::where('payment_id', $refund->payment_id)
            ->where('gateway', $refund->gateway)
            ->where('status', 'flagged')
            ->orderBy('id')->get()
            ->first(fn (PaymentReconciliation $record) => !empty($record->payload['possible_duplicate'])
                && ($record->payload['gateway_status'] ?? null) === 'pending'
                && ((int) ($record->refund_id ?? 0) === (int) $refund->id
                    || (int) ($record->payload['possible_duplicate_of_refund_id'] ?? 0)
                        === (int) $refund->id));
    }

    public function refresh(?User $admin, Refund $refund, bool $forceRefundList = false): array
    {
        $current = $refund->fresh() ?? $refund;

        // Own-refresh possible-duplicate closure: a processed refund
        // normally no-ops, but a pending possible duplicate flagged
        // against it (manual/no-id money possibly re-reported under
        // a gateway id) must still be polled — the list showing it
        // failed closes the flag truthfully (match/extra failed
        // reconciliation below), showing it processed updates the
        // flag, and absence never auto-dismisses it. Force the list
        // (Paystack) so the possible-duplicate entry itself, not
        // just the stored original reference, is seen.
        $pendingPossibleDuplicate = $current->status === Refund::STATUS_PROCESSED
            ? $this->pendingPossibleDuplicateForRefund($current) : null;
        if ($pendingPossibleDuplicate !== null) {
            $forceRefundList = true;
        }

        if (!in_array($current->status, [
            Refund::STATUS_APPROVED,
            Refund::STATUS_PROCESSING,
            Refund::STATUS_FAILED,
        ], true) && $pendingPossibleDuplicate === null) {
            return ['refund' => $current, 'gateway_error' => null];
        }

        $gateway = $current->gateway;
        $secret = config("services.{$gateway}.secret_key");
        $base = rtrim((string) config("services.{$gateway}.payment_url"), '/');

        if (!$secret || !$base) {
            return ['refund' => $current, 'gateway_error' => 'Payment gateway is not configured.'];
        }

        try {
            if ($gateway === 'paystack' && $current->gateway_refund_reference && !$forceRefundList) {
                $response = Http::withToken($secret)->acceptJson()
                    ->get($base . '/refund/' . rawurlencode($current->gateway_refund_reference));
                $data = $response->json('data');
                if (!$response->successful() || $response->json('status') !== true || !is_array($data)) {
                    return ['refund' => $current, 'gateway_error' => 'Could not fetch the refund status from Paystack.'];
                }

                return $this->normalizeRefreshResult($this->applyGatewayOutcome(
                    $current,
                    $this->normalizeGatewayRefund($gateway, $data),
                    $admin?->id,
                    'refresh',
                ));
            }

            if ($gateway === 'paystack') {
                $payment = $current->payment()->first();
                // Absence snapshot BEFORE the HTTP fetch: entries/
                // records first seen or changed after this point
                // are concurrent truth the list snapshot cannot
                // prove absent, and are never absence-closed.
                $absenceSnapshot = $this->absenceSnapshot($payment);
                // Proof-of-absence must be COMPLETE, and the gateway's
                // own page size / pageCount cannot be trusted: we ask
                // for perPage=100, but the gateway may cap pages far
                // smaller (a "short" first page is then not the last
                // page) or under-report pageCount. A short page is
                // NEVER the end of the walk — a short middle page
                // must not hide later entries — so walk until an
                // empty page (plus one confirming page, in case the
                // empty page was itself a middle page), always
                // walking at least the claimed pageCount, with a sane
                // page cap. Any page
                // failing, a claimed pageCount beyond the cap, a
                // repeated page (pagination not advancing), or walking
                // past the cap means absence is unproven and retry
                // stays blocked (gateway_error).
                $list = [];
                $page = 1;
                $claimedPageCount = 0;
                $emptyPagesSeen = 0;
                $seenPageSignatures = [];
                while (true) {
                    if ($page > self::MAX_REFUND_LIST_PAGES) {
                        return ['refund' => $current, 'gateway_error' => 'The gateway refund list is too long to verify completely, so absence of a previous refund is not proven.'];
                    }
                    $response = Http::withToken($secret)->acceptJson()
                        ->get($base . '/refund', [
                            'transaction' => $payment?->gateway_reference,
                            'perPage' => 100,
                            'page' => $page,
                        ]);
                    $pageData = $response->json('data');
                    if (!$response->successful() || $response->json('status') !== true
                        || !is_array($pageData) || !array_is_list($pageData)) {
                        return ['refund' => $current, 'gateway_error' => 'Could not fetch the complete refund list from Paystack.'];
                    }
                    $pageCount = $response->json('meta.pageCount');
                    if (is_numeric($pageCount)) {
                        if ((int) $pageCount > self::MAX_REFUND_LIST_PAGES) {
                            return ['refund' => $current, 'gateway_error' => 'The gateway refund list is too long to verify completely, so absence of a previous refund is not proven.'];
                        }
                        $claimedPageCount = max($claimedPageCount, (int) $pageCount);
                    }
                    $signature = json_encode(array_map(
                        fn ($item) => is_array($item) ? ($item['id'] ?? null) : null,
                        $pageData,
                    ));
                    if ($pageData !== [] && in_array($signature, $seenPageSignatures, true)) {
                        return ['refund' => $current, 'gateway_error' => 'The gateway refund list repeated a page, so absence of a previous refund is not proven.'];
                    }
                    $seenPageSignatures[] = $signature;
                    $list = array_merge($list, $pageData);

                    if (count($pageData) === 0) {
                        $emptyPagesSeen++;
                        // Two consecutive empty pages at/past the
                        // claimed page count: the list is exhausted.
                        // One empty page may be a short/empty middle
                        // page with entries behind it.
                        if ($emptyPagesSeen >= 2 && $page >= $claimedPageCount) {
                            break;
                        }
                    } else {
                        $emptyPagesSeen = 0;
                    }
                    $page++;
                }

                // Apply phase is one graph-locked money unit (the
                // HTTP list fetch above stayed outside any
                // transaction): sibling signals, extras, stale
                // closure, match application and proof-of-absence
                // release serialize against dismiss/adjust/webhook
                // on this payment and retry whole on deadlock.
                return $this->transact(function () use ($admin, $current, $gateway, $payment, $list, $absenceSnapshot) {
                $this->lockGraphForRefund($current);
                $current = $current->fresh() ?? $current;
                [$match, $blocker, $extras, $settledEntryIds, $siblingSignals] =
                    $this->analyzePaystackRefundList($current, $list);

                // Sibling entries are routed to their sibling refund
                // (by merchant note / stored reference) and applied
                // there — never discarded as "claimed by someone
                // else". A sibling discrepancy flags and blocks this
                // payment exactly like a local one.
                foreach ($siblingSignals as $siblingSignal) {
                    $siblingResult = $this->applyGatewayOutcome(
                        $siblingSignal['refund'],
                        $this->normalizeGatewayRefund($gateway, $siblingSignal['item']),
                        $admin?->id,
                        'refresh',
                    );
                    if ($siblingResult['gateway_error'] !== null
                        && $siblingSignal['outcome'] !== 'failed') {
                        $blocker ??= $siblingResult['gateway_error'];
                    }
                    // An entry previously flagged unclaimed that a
                    // sibling has now accounted for no longer blocks.
                    $routedEntry = $this->ledger->entryFor(
                        $gateway,
                        isset($siblingSignal['item']['id'])
                            ? (string) $siblingSignal['item']['id'] : null,
                    );
                    if ($routedEntry
                        && $routedEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                        && $routedEntry->accountedKobo() === $routedEntry->amountKobo()) {
                        PaymentReconciliation::where('gateway', $gateway)
                            ->where('payment_id', $current->payment_id)
                            ->where('gateway_reference', (string) $routedEntry->gateway_entry_id)
                            ->where('reason', 'unclaimed_gateway_refund')
                            ->where('status', 'flagged')
                            ->update([
                                'status' => 'resolved_adjusted',
                                'refund_id' => $siblingSignal['refund']->id,
                                'resolved_at' => now(),
                                'resolution_reason' => 'Gateway entry claimed and accounted by its sibling refund.',
                            ]);
                    }
                }

                // Every non-match entry is recorded in the ledger
                // and, when it is not definitively failed, flagged —
                // never discarded. Duplicate entries naming this
                // refund attach to it; unclaimed entries stay
                // unmatched (refund_id null) on the payment.
                foreach ($extras as $extra) {
                    $item = $extra['item'];
                    if (!isset($item['id'])) {
                        continue;
                    }
                    $amountKobo = isset($item['amount']) && is_numeric($item['amount'])
                        ? (int) $item['amount'] : 0;
                    if ($amountKobo < 0) {
                        // Negative gateway figure: rejected, flagged
                        // for an admin dismiss exit, never recorded
                        // as money movement.
                        $this->flagRefundReconciliation(
                            $current,
                            $extra['kind'] === 'duplicate'
                                ? 'duplicate_gateway_refund'
                                : 'unclaimed_gateway_refund',
                            (string) $item['id'] . ':negative:' . $amountKobo,
                            $amountKobo,
                            [
                                'gateway_status' => $extra['outcome'],
                                'gateway_refund_id' => (string) $item['id'],
                                'invalid_negative_amount' => true,
                            ],
                            $admin?->id,
                        );
                        continue;
                    }
                    // Possible-duplicate -> failed in the list:
                    // reconcile the flag truthfully instead of
                    // minting a failed entry that poisons its exits.
                    if ($extra['outcome'] === 'failed' && $payment) {
                        $reconciled = $this->reconcilePossibleDuplicateFailed(
                            $payment, $gateway, (string) $item['id'],
                            $amountKobo, $item,
                            $extra['kind'] === 'duplicate'
                                ? (int) $current->id
                                : ($extra['note_refund_id'] ?? null),
                        );
                        if ($reconciled !== null) {
                            if ($reconciled === 'contradicted') {
                                $blocker ??= 'A possible-duplicate gateway refund '
                                    . 'reported processed was later reported failed; '
                                    . 'it remains flagged for review and re-issuing '
                                    . 'could double-refund.';
                            }
                            continue;
                        }
                    }
                    // Possible duplicate of weak-identity accounted
                    // money (see flagPossibleDuplicate): flag the
                    // delta/merge/distinct exits instead of minting
                    // a second full-amount entry from the list.
                    if ($extra['outcome'] !== 'failed' && $payment
                        && $this->ledger->entryFor($gateway, (string) $item['id']) === null) {
                        $possibleCandidate = $this->ledger
                            ->findPossibleDuplicateCandidate(
                                $gateway, $payment, $amountKobo,
                                $this->ledger->evidenceFromSignal([
                                    'raw' => $item,
                                    'entry_id' => (string) $item['id'],
                                    'note_refund_id' => $extra['note_refund_id'] ?? null,
                                ], $payment),
                            );
                        if ($possibleCandidate) {
                            $this->flagPossibleDuplicate(
                                $extra['kind'] === 'duplicate' ? $current : null,
                                $payment, $gateway, (string) $item['id'],
                                $amountKobo, $extra['outcome'], $item,
                                $possibleCandidate, $admin?->id,
                            );
                            $blocker ??= 'A gateway refund entry in this list may duplicate '
                                . 'money already accounted under a manual/no-id confirmation '
                                . 'and has been flagged for review; re-issuing could '
                                . 'double-refund.';
                            continue;
                        }
                    }
                    $recorded = $this->ledger->recordSignal([
                        'refund' => $extra['kind'] === 'duplicate' ? $current : null,
                        'payment' => $payment,
                        'gateway' => $gateway,
                        'entry_id' => (string) $item['id'],
                        'note_refund_id' => $extra['note_refund_id'] ?? null,
                        'outcome' => $extra['outcome'],
                        'amount_kobo' => $amountKobo,
                        'source' => 'refresh',
                        'kind' => $extra['kind'] === 'duplicate'
                            ? GatewayRefundEntry::KIND_DUPLICATE
                            : GatewayRefundEntry::KIND_UNMATCHED,
                        'raw' => $item,
                    ]);
                    if (!empty($recorded['conflict'])) {
                        if ($this->conflictDismissedIdentical(
                            $gateway,
                            (string) $item['id'] . ':conflict:payment:' . $current->payment_id,
                            'unclaimed_gateway_refund', $amountKobo,
                            $extra['outcome'],
                        )) {
                            continue; // Dismissal sticky, no re-block.
                        }
                        // Foreign entry reference in this payment's
                        // list: the owner's entry/record are never
                        // mutated or stolen. Flag a conflict on THIS
                        // payment (dismiss exit) and block re-issue.
                        $foreignEntry = $recorded['entry'];
                        $this->flagRefundReconciliation(
                            $current,
                            'unclaimed_gateway_refund',
                            (string) $item['id'] . ':conflict:payment:' . $current->payment_id,
                            $amountKobo,
                            [
                                'gateway_status' => $extra['outcome'],
                                'gateway_refund_id' => (string) $item['id'],
                                'conflicting_refund_id' => $foreignEntry?->refund_id,
                                'conflicting_payment_id' => $foreignEntry?->payment_id,
                                'foreign_entry_conflict' => true,
                            ],
                            $admin?->id,
                            reopenResolved: true,
                        );
                        PaymentReconciliation::where('gateway', $gateway)
                            ->where('gateway_reference', (string) $item['id'] . ':conflict:payment:' . $current->payment_id)
                            ->where('reason', 'unclaimed_gateway_refund')
                            ->where('status', 'flagged')
                            ->update(['refund_id' => null]);
                        $blocker ??= 'A gateway refund entry in this list belongs to another payment/refund and has been flagged for review; re-issuing could double-refund.';
                        continue;
                    }
                    if ($extra['outcome'] === 'failed'
                        && $recorded['entry']->status !== GatewayRefundEntry::STATUS_PROCESSED) {
                        // Definitively failed duplicate/unclaimed
                        // entry: no money left; close any flagged
                        // record for it and re-sync the refund. A
                        // failed signal contradicted by a processed
                        // entry falls through and stays flagged
                        // (money left) with an adjust/dismiss exit.
                        PaymentReconciliation::where('gateway', $gateway)
                            ->where('payment_id', $current->payment_id)
                            ->where('gateway_reference', (string) $item['id'])
                            ->whereIn('reason', [
                                'duplicate_gateway_refund',
                                'unclaimed_gateway_refund',
                            ])
                            ->where('status', 'flagged')
                            ->update([
                                'status' => 'resolved_dismissed',
                                'resolved_at' => now(),
                                'resolution_reason' => 'Gateway entry reported failed on refresh; no money left for it.',
                            ]);
                        if ($extra['kind'] === 'duplicate') {
                            $this->ledger->syncRefund($current->fresh() ?? $current);
                        }
                        continue;
                    }
                    $entry = $recorded['entry'];
                    $alreadyAccounted = $entry->status === GatewayRefundEntry::STATUS_PROCESSED
                        && $entry->accountedKobo() === $entry->amountKobo()
                        && $entry->resolution !== null;
                    // Dismissed entry re-seen unchanged on refresh:
                    // proof stands, no re-flag, no blocker.
                    $dismissedUnchanged = $entry->isDismissed()
                        && !$recorded['superseded_resolution'];
                    if (!$alreadyAccounted && !$dismissedUnchanged) {
                        $this->flagRefundReconciliation(
                            $current,
                            $extra['kind'] === 'duplicate'
                                ? 'duplicate_gateway_refund'
                                : 'unclaimed_gateway_refund',
                            (string) $item['id'],
                            $entry->status === GatewayRefundEntry::STATUS_PENDING
                                ? $entry->maxPendingKobo() : $entry->amountKobo(),
                            [
                                'gateway_status' => $entry->status === GatewayRefundEntry::STATUS_PROCESSED
                                    ? 'processed' : $extra['outcome'],
                                'gateway_refund_id' => (string) $item['id'],
                                'merchant_note' => $item['merchant_note'] ?? null,
                                'accounted_amount' => PaymentService::naira(
                                    $entry->accountedKobo()
                                ),
                            ],
                            $admin?->id,
                            reopenResolved: $recorded['superseded_resolution']
                                || $recorded['landed']
                                || $recorded['amount_changed'],
                        );
                    }
                    if ($extra['kind'] === 'unclaimed') {
                        // Not this refund's money (yet): unlink so
                        // accepting this refund cannot close it.
                        PaymentReconciliation::where('gateway', $current->gateway)
                            ->where('payment_id', $current->payment_id)
                            ->where('gateway_reference', (string) $item['id'])
                            ->where('reason', 'unclaimed_gateway_refund')
                            ->where('status', 'flagged')
                            ->update(['refund_id' => null]);
                    } else {
                        $this->ledger->syncRefund($current->fresh() ?? $current);
                    }
                }

                // Ledger + list consistency: flagged entries absent
                // from this complete list, or now definitively
                // failed, no longer block.
                $absenceBlocker = $this->closeStaleGatewayEntryRecords(
                    $current, $list, $settledEntryIds, $absenceSnapshot,
                );
                $blocker ??= $absenceBlocker;
                $current = $current->fresh() ?? $current;

                if ($match) {
                    $matchOutcome = $this->normalizeGatewayRefund($gateway, $match);
                    if ($matchOutcome['outcome'] === 'failed' && $payment) {
                        // Possible-duplicate -> failed as the match:
                        // reconcile the flag truthfully; this refund
                        // is not settled/failed by that signal and
                        // the admin exit stays on the refund.
                        $reconciled = $this->reconcilePossibleDuplicateFailed(
                            $payment, $gateway,
                            isset($match['id']) ? (string) $match['id'] : null,
                            $matchOutcome['amount_kobo'], $match,
                            (int) $current->id,
                        );
                        if ($reconciled !== null) {
                            return [
                                'refund' => $current->fresh() ?? $current,
                                'gateway_error' => $reconciled === 'contradicted'
                                    ? 'A possible-duplicate gateway refund reported '
                                        . 'processed was later reported failed; it '
                                        . 'remains flagged for review.'
                                    : 'This possible-duplicate gateway refund was '
                                        . 'reported failed, so no money left for it '
                                        . 'and its flag has been closed; this refund '
                                        . 'was not settled by it.',
                            ];
                        }
                    }
                    if ($matchOutcome['outcome'] === 'failed' && $blocker !== null) {
                        // Our attempt failed, but an unclaimed
                        // non-failed gateway refund also exists:
                        // adopting the failure would release the cap
                        // and allow re-issue over money that already
                        // left. Stay in-flight and surface the blocker.
                        return ['refund' => $current, 'gateway_error' => $blocker];
                    }
                    // Duplicate processed entries were recorded in
                    // the ledger above; applying the match parks /
                    // settles at the ledger processed SUM, never
                    // just the match tie-winner.
                    $applied = $this->normalizeRefreshResult($this->applyGatewayOutcome(
                        $current,
                        $matchOutcome,
                        $admin?->id,
                        'refresh',
                    ));
                    if ($blocker !== null && $applied['gateway_error'] === null) {
                        // Adopted our refund, but another gateway
                        // refund is unaccounted for: surface it
                        // instead of silently discarding it.
                        $applied['gateway_error'] = $blocker;
                    }

                    return $applied;
                }
                if ($blocker !== null) {
                    // An unclaimed/duplicate gateway refund exists for
                    // this transaction (any amount): the previous
                    // attempt may have landed under a different
                    // amount, or money left via the dashboard.
                    // Re-issue is blocked until an admin accounts
                    // for it.
                    return ['refund' => $current, 'gateway_error' => $blocker];
                }

                // Definitive proof-of-absence.
                if ($current->status === Refund::STATUS_PROCESSING && $current->claim_token !== null) {
                    if (!$this->claimIsStale($current)) {
                        // Issuance may still be in flight; the list
                        // cannot prove absence yet.
                        return ['refund' => $current, 'gateway_error' => 'This refund is already being issued to the gateway.'];
                    }
                    // Stale claim + proof-of-absence: release the claim
                    // back to approved so retry can CAS-claim it.
                    $released = Refund::whereKey($current->id)
                        ->where('status', Refund::STATUS_PROCESSING)
                        ->where('claim_token', $current->claim_token)
                        ->update([
                            'status' => Refund::STATUS_APPROVED,
                            'claim_token' => null,
                            'claim_claimed_at' => null,
                            'failure_reason' => 'Previous issuance attempt outcome was unknown; '
                                . 'the gateway confirms no refund exists for this transaction, so it is safe to retry.',
                        ]);
                    if ($released === 1) {
                        $current = $current->fresh();
                        $this->audit('refund.claim_released_proof_of_absence', $current, $admin?->id);
                    }
                }

                return ['refund' => $current->fresh() ?? $current, 'gateway_error' => null];
                });
            }

            // Flutterwave
            $pollReference = $pendingPossibleDuplicate !== null
                && !empty($pendingPossibleDuplicate->payload['gateway_refund_id'])
                ? (string) $pendingPossibleDuplicate->payload['gateway_refund_id']
                : $current->gateway_refund_reference;
            if (!$pollReference) {
                return [
                    'refund' => $current,
                    'gateway_error' => 'No Flutterwave refund id is stored for this refund, so its status cannot be polled.',
                ];
            }

            $response = Http::withToken($secret)->acceptJson()
                ->get($base . '/refunds/' . rawurlencode($pollReference));
            $data = $response->json('data');
            if (!$response->successful() || $response->json('status') !== 'success' || !is_array($data)) {
                return ['refund' => $current, 'gateway_error' => 'Could not fetch the refund status from Flutterwave.'];
            }

            return $this->normalizeRefreshResult($this->applyGatewayOutcome(
                $current,
                $this->normalizeGatewayRefund($gateway, $data),
                $admin?->id,
                'refresh',
            ));
        } catch (\Throwable $e) {
            Log::warning('Refund status refresh failed', [
                'gateway' => $gateway,
                'refund_id' => $current->id,
                'error' => $e->getMessage(),
            ]);

            return ['refund' => $current, 'gateway_error' => 'Could not reach the gateway to refresh the refund status.'];
        }
    }

    /**
     * Analyze Paystack's refund list for a transaction.
     *
     * Returns [match, blocker, extras, settledEntryIds, siblingSignals]:
     *  - match: the gateway entry that is THIS refund's original —
     *    stored gateway reference, else merchant_note "Refund #<id>"
     *    naming this refund (processed > pending > failed), else an
     *    unclaimed entry for exactly this amount with no note.
     *  - extras: every other entry naming this refund (duplicate) or
     *    naming nobody (unclaimed), including failed ones; the
     *    caller records each in the ledger and flags non-failed
     *    ones. A match tie never discards them.
     *  - siblingSignals: entries naming a sibling refund on the same
     *    payment (merchant note or stored reference), whatever the
     *    sibling's status; the caller routes each signal to that
     *    sibling so its money is applied/flagged there, never
     *    discarded as merely "claimed".
     *  - blocker: human-readable form of the first extra (or of an
     *    unidentifiable entry), null when the list is fully accounted.
     *  - settledEntryIds: entry ids that no longer block (the match,
     *    definitively failed entries).
     *
     * @return array{0: ?array, 1: ?string, 2: array, 3: array, 4: array}
     */
    private function analyzePaystackRefundList(Refund $refund, array $list): array
    {
        $siblings = Refund::where('payment_id', $refund->payment_id)
            ->whereKeyNot($refund->id)
            ->get();
        $siblingByReference = [];
        foreach ($siblings as $sibling) {
            if ($sibling->gateway_refund_reference !== null) {
                $siblingByReference[(string) $sibling->gateway_refund_reference] = $sibling;
            }
        }
        $siblingById = $siblings->keyBy(fn (Refund $s) => (int) $s->id);

        $rank = function (array $item): int {
            $status = strtolower((string) ($item['status'] ?? ''));

            return match ($status) {
                'processed', 'success', 'successful', 'completed' => 3,
                'failed' => 1,
                default => 2,
            };
        };
        $noteRefundId = function (array $item): ?int {
            if (isset($item['merchant_note']) && is_string($item['merchant_note'])
                && preg_match('/Refund #(\d+)/', $item['merchant_note'], $m)) {
                return (int) $m[1];
            }

            return null;
        };
        $outcomeOf = fn (array $item): string => match ($rank($item)) {
            3 => 'processed',
            1 => 'failed',
            default => 'pending',
        };

        // Dedupe by gateway entry id (pagination overlap): keep the
        // highest-ranked sighting, latest on a tie.
        $entries = [];
        $unidentifiable = false;
        foreach ($list as $item) {
            if (!is_array($item) || !isset($item['id'])) {
                $unidentifiable = true;
                continue;
            }
            $id = (string) $item['id'];
            if (!isset($entries[$id]) || $rank($item) >= $rank($entries[$id])) {
                $entries[$id] = $item;
            }
        }

        // A known entry owned by another payment, or by a refund
        // that is neither this refund nor a sibling on this payment,
        // is foreign: excluded from match candidates and sibling
        // routing even when its merchant note names a local refund
        // or a local stored reference points at it. It surfaces as
        // a conflict extra; the genuine entry matches instead.
        $isForeignKnown = function (array $item) use ($refund, $siblingById): bool {
            $known = $this->ledger->entryFor($refund->gateway, (string) $item['id']);

            return $known !== null && (
                ($known->payment_id !== null
                    && (int) $known->payment_id !== (int) $refund->payment_id)
                || ($known->refund_id !== null
                    && (int) $known->refund_id !== (int) $refund->id
                    && !isset($siblingById[(int) $known->refund_id]))
            );
        };

        // Classify each entry's target refund.
        $targetOf = function (array $item) use ($refund, $noteRefundId, $siblingById, $siblingByReference, $isForeignKnown): ?Refund {
            if ($isForeignKnown($item)) {
                return null;
            }
            // Entry identity beats merchant note: a known entry id
            // (ledger owner or stored reference) routes to its own
            // refund even when the note names another refund
            // (note-vs-reference misroute parks the correct refund).
            $ledgerEntry = $this->ledger->entryFor($refund->gateway, (string) $item['id']);
            if ($ledgerEntry && $ledgerEntry->refund_id !== null) {
                if ((int) $ledgerEntry->refund_id === (int) $refund->id) {
                    return $refund;
                }
                if (isset($siblingById[(int) $ledgerEntry->refund_id])) {
                    return $siblingById[(int) $ledgerEntry->refund_id];
                }
            }
            if ($refund->gateway_refund_reference !== null
                && (string) $item['id'] === (string) $refund->gateway_refund_reference) {
                return $refund;
            }
            if (isset($siblingByReference[(string) $item['id']])) {
                return $siblingByReference[(string) $item['id']];
            }
            $noteId = $noteRefundId($item);
            if ($noteId === (int) $refund->id) {
                return $refund;
            }
            if ($noteId !== null && isset($siblingById[$noteId])) {
                return $siblingById[$noteId];
            }

            return null;
        };

        // Match: stored reference first, then best-ranked entry
        // naming this refund, then an exact-amount unclaimed entry.
        $match = null;
        $matchRank = 0;
        foreach ($entries as $item) {
            $target = $targetOf($item);
            $knownIsForeign = $isForeignKnown($item);
            $isCandidate = !$knownIsForeign
                && $target !== null && (int) $target->id === (int) $refund->id;
            if (!$isCandidate && !$knownIsForeign && $target === null && $noteRefundId($item) === null
                && isset($item['amount']) && is_numeric($item['amount'])
                && (int) $item['amount'] === PaymentService::kobo($refund->amount)
                // No-note attribution is never guessed when a
                // sibling refund has the same amount: the entry
                // flags unclaimed instead of settling this refund.
                && !$siblings->contains(
                    fn (Refund $sibling) => PaymentService::kobo($sibling->amount)
                        === PaymentService::kobo($refund->amount)
                )) {
                $isCandidate = true;
            }
            if (!$isCandidate) {
                continue;
            }
            $isStoredReference = $refund->gateway_refund_reference !== null
                && (string) $item['id'] === (string) $refund->gateway_refund_reference;
            $score = $rank($item) + ($isStoredReference ? 10 : 0);
            if ($score > $matchRank) {
                $match = $item;
                $matchRank = $score;
            }
        }

        $extras = [];
        $siblingSignals = [];
        $settledEntryIds = [];
        $blocker = $unidentifiable
            ? 'The gateway refund list contains an entry that cannot be identified, so absence of a previous refund is not proven.'
            : null;

        foreach ($entries as $entryKey => $item) {
            $id = (string) $entryKey;
            if ($match !== null && (string) $match['id'] === $id) {
                $settledEntryIds[] = $id;
                continue;
            }
            $target = $targetOf($item);
            if ($target !== null && (int) $target->id !== (int) $refund->id) {
                $siblingSignals[] = [
                    'refund' => $target,
                    'item' => $item,
                    'outcome' => $outcomeOf($item),
                ];
                continue;
            }
            $kind = $target !== null ? 'duplicate' : 'unclaimed';
            $outcome = $outcomeOf($item);
            // A dismissed entry re-seen at the same amount/status,
            // or an accounted processed entry, is settled truth:
            // it neither blocks retry/refresh nor re-flags. Any
            // amount/status change makes it a blocker again and
            // recordSignal supersedes the dismissal.
            $knownEntry = $this->ledger->entryFor($refund->gateway, (string) $item['id']);
            $itemAmountKobo = isset($item['amount']) && is_numeric($item['amount'])
                ? (int) $item['amount'] : null;
            $settledKnown = $knownEntry !== null
                && ($knownEntry->payment_id === null
                    || (int) $knownEntry->payment_id === (int) $refund->payment_id)
                && ($knownEntry->refund_id === null
                    || (int) $knownEntry->refund_id === (int) $refund->id)
                && $itemAmountKobo !== null
                && $outcome === $knownEntry->status
                && (($knownEntry->isDismissed()
                        && ($itemAmountKobo === $knownEntry->amountKobo()
                            // Dismissed pending re-seen lower: no
                            // new money beyond the dismissed max.
                            || ($outcome === 'pending'
                                && $itemAmountKobo <= $knownEntry->maxPendingKobo())))
                    || ($itemAmountKobo === $knownEntry->amountKobo()
                        && $knownEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                        && $knownEntry->accountedKobo() === $knownEntry->amountKobo()
                        && $knownEntry->resolution !== null));
            if ($settledKnown) {
                $settledEntryIds[] = $id;
                // Still record the sighting (last_seen) via extras,
                // but with no blocker; refresh flagging skips it.
                $extras[] = [
                    'item' => $item,
                    'kind' => $kind,
                    'outcome' => $outcome,
                    'note_refund_id' => $noteRefundId($item),
                ];
                continue;
            }
            $extras[] = [
                'item' => $item,
                'kind' => $kind,
                'outcome' => $outcome,
                'note_refund_id' => $noteRefundId($item),
            ];
            if ($outcome === 'failed') {
                $settledEntryIds[] = $id;
                continue;
            }
            if ($isForeignKnown($item) && $itemAmountKobo !== null
                && $this->conflictDismissedIdentical(
                    $refund->gateway,
                    $id . ':conflict:payment:' . $refund->payment_id,
                    'unclaimed_gateway_refund', $itemAmountKobo, $outcome,
                )) {
                $settledEntryIds[] = $id;
                continue; // Dismissed conflict: sticky, no blocker.
            }
            $blocker ??= ($kind === 'duplicate'
                ? 'A duplicate gateway refund (id ' . $item['id']
                : 'An unclaimed gateway refund (id ' . $item['id'])
                . (isset($item['amount']) && is_numeric($item['amount'])
                    ? ', NGN ' . PaymentService::naira((int) $item['amount'])
                    : '')
                . ') exists for this transaction and is not accounted for locally, '
                . 'so re-issuing this refund could double-refund. Account for it in the gateway dashboard first.';
        }

        return [$match, $blocker, $extras, $settledEntryIds, $siblingSignals];
    }

    /**
     * Snapshot of a payment's ledger entries/records taken BEFORE a
     * refresh list fetch. Absence closure may only touch rows that
     * existed, unchanged, at fetch start: anything first seen or
     * changed during the fetch is concurrent truth the list
     * snapshot cannot prove absent.
     *
     * @return array{started_at: mixed, entries: array<int, string>,
     *               records: array<int, string>}
     */
    private function absenceSnapshot(?Payment $payment): array
    {
        $snapshot = ['started_at' => now(), 'entries' => [], 'records' => []];
        if (!$payment || !GatewayRefundLedger::tableExists()) {
            return $snapshot;
        }
        $refundIds = Refund::where('payment_id', $payment->id)->pluck('id');
        $entries = GatewayRefundEntry::where(fn ($q) => $q
            ->where('payment_id', $payment->id)
            ->orWhereIn('refund_id', $refundIds))->get();
        foreach ($entries as $entry) {
            $snapshot['entries'][(int) $entry->id] = $this->entryFingerprint($entry);
        }
        $records = PaymentReconciliation::where('payment_id', $payment->id)->get();
        foreach ($records as $record) {
            $snapshot['records'][(int) $record->id] = $this->recordFingerprint($record);
        }

        return $snapshot;
    }

    private function entryFingerprint(GatewayRefundEntry $entry): string
    {
        return json_encode([
            $entry->refund_id, $entry->payment_id, $entry->gateway_entry_id,
            $entry->kind, $entry->status, $entry->amountKobo(),
            $entry->maxPendingKobo(), $entry->accountedKobo(),
            $entry->resolution, $entry->source,
            $entry->first_seen_at?->toJSON(), $entry->last_seen_at?->toJSON(),
            $entry->updated_at?->toJSON(),
        ]);
    }

    private function recordFingerprint(PaymentReconciliation $record): string
    {
        return json_encode([
            $record->refund_id, $record->payment_id,
            $record->gateway_reference, $record->reason, $record->status,
            $record->amount === null ? null : PaymentService::kobo($record->amount),
            $record->payload['gateway_status'] ?? null,
        ]);
    }

    /**
     * Ledger + complete-list consistency: flagged duplicate/unclaimed
     * records whose entry is absent from the complete list no longer
     * block; their ledger entries are marked failed (the gateway's
     * complete list proves the entry does not exist for this
     * transaction) so a later processed webhook for the same entry
     * is a landing that supersedes the dismissal and re-flags.
     * Accounted processed entries are never touched by absence.
     *
     * Absence NEVER closes/fails, and never silently releases the
     * reservation of:
     *  - possible-duplicate records (delta/merge/distinct is an
     *    admin adjudication; the sweep never destroys the flag);
     *  - entries/records first seen or changed after the list fetch
     *    started (concurrent webhook truth; snapshot guard);
     *  - synthetic no-id entries/records, which are absent from
     *    every gateway id list by construction;
     *  - entries/records owned by a sibling refund (refreshing one
     *    refund cannot kill another refund's entries).
     * Guarded unresolved truth returns a blocker so proof-of-
     * absence/re-issue stays blocked until an admin exit resolves it.
     */
    private function closeStaleGatewayEntryRecords(
        Refund $refund,
        array $list,
        array $settledEntryIds,
        array $absenceSnapshot = [],
    ): ?string {
        $presentIds = [];
        foreach ($list as $item) {
            if (is_array($item) && isset($item['id'])) {
                $presentIds[] = (string) $item['id'];
            }
        }
        $blocker = null;
        // Entries THIS sweep itself closed: their fingerprint now
        // differs from the pre-fetch snapshot because of the sweep's
        // own mutation, not concurrent truth. Excluding them lets a
        // genuinely stale entry, its record, and a stale claim all
        // resolve in ONE refresh; entries first seen/changed during
        // the fetch by anyone else stay guarded.
        $selfMutatedEntryIds = [];
        $entryGuarded = function (GatewayRefundEntry $entry) use ($refund, $absenceSnapshot, &$selfMutatedEntryIds): bool {
            if (in_array((int) $entry->id, $selfMutatedEntryIds, true)) {
                return false;
            }
            if ($entry->gateway_entry_id !== null
                && str_starts_with((string) $entry->gateway_entry_id, 'no-id:')) {
                return true; // Synthetic: absent from id lists always.
            }
            if ($entry->refund_id !== null
                && (int) $entry->refund_id !== (int) $refund->id) {
                return true; // Sibling-owned: not this refresh's to kill.
            }
            if ($absenceSnapshot !== []) {
                $known = $absenceSnapshot['entries'][(int) $entry->id] ?? null;
                if ($known === null
                    || $known !== $this->entryFingerprint($entry)) {
                    return true; // First seen / changed during fetch.
                }
            }

            return false;
        };
        $entryBlocksAbsence = function (GatewayRefundEntry $entry) use ($refund): bool {
            if ($entry->isDismissed()) {
                return false;
            }

            return ($entry->status === GatewayRefundEntry::STATUS_PENDING
                    && (!$entry->isOriginal()
                        || $entry->refund_id === null
                        || (int) $entry->refund_id === (int) $refund->id))
                || ($entry->status === GatewayRefundEntry::STATUS_PROCESSED
                    && $entry->accountedKobo() !== $entry->amountKobo())
                || ($entry->refund_id === null
                    && $entry->status !== GatewayRefundEntry::STATUS_FAILED);
        };
        $absenceBlocker = 'A gateway refund entry absent from the refresh list '
            . 'cannot be proven absent (it was first seen or changed during '
            . 'the refresh, has no gateway id, or belongs to another refund) '
            . 'and remains flagged/reserved for review; re-issuing could '
            . 'double-refund.';

        // Pending unaccounted entries absent from the complete list
        // did not land: mark them failed so proof-of-absence and the
        // ledger agree (a later signal supersedes and re-flags).
        if (GatewayRefundLedger::tableExists()) {
            $stalePending = GatewayRefundEntry::where('payment_id', $refund->payment_id)
                ->where('gateway', $refund->gateway)
                ->where('status', GatewayRefundEntry::STATUS_PENDING)
                ->where('accounted_amount', 0)
                ->whereNotNull('gateway_entry_id')
                ->get()
                ->filter(fn (GatewayRefundEntry $e) => !in_array(
                    (string) $e->gateway_entry_id, $presentIds, true,
                ));
            foreach ($stalePending as $staleEntry) {
                if ($entryGuarded($staleEntry)) {
                    if ($entryBlocksAbsence($staleEntry)) {
                        $blocker ??= $absenceBlocker;
                    }
                    continue;
                }
                $staleEntry->update([
                    'status' => GatewayRefundEntry::STATUS_FAILED,
                    'resolution' => 'dismissed',
                    'resolved_at' => now(),
                    'source' => 'refresh',
                    'last_seen_at' => now(),
                ]);
                $selfMutatedEntryIds[] = (int) $staleEntry->id;
                if ($staleEntry->refund_id) {
                    $owner = Refund::find($staleEntry->refund_id);
                    if ($owner && $owner->status !== Refund::STATUS_PROCESSED) {
                        $this->ledger->syncRefund($owner);
                    }
                }
            }
        }

        // Processed unaccounted duplicate/unmatched entries already
        // dismissed by an admin and absent from the complete list
        // are likewise proven absent: fail them so the ledger block
        // lifts (a later landing supersedes and re-flags).
        if (GatewayRefundLedger::tableExists()) {
            $dismissedEntryIds = PaymentReconciliation::where('payment_id', $refund->payment_id)
                ->where('gateway', $refund->gateway)
                ->where('status', 'resolved_dismissed')
                ->whereIn('reason', ['duplicate_gateway_refund', 'unclaimed_gateway_refund'])
                ->pluck('gateway_reference')
                ->map(fn ($ref) => (string) $ref)
                ->all();
            $staleProcessed = GatewayRefundEntry::where('payment_id', $refund->payment_id)
                ->where('gateway', $refund->gateway)
                ->where('status', GatewayRefundEntry::STATUS_PROCESSED)
                ->where('accounted_amount', 0)
                ->where(fn ($q) => $q->where('resolution', 'dismissed')
                    ->orWhereIn('gateway_entry_id', $dismissedEntryIds))
                ->whereIn('kind', [
                    GatewayRefundEntry::KIND_DUPLICATE,
                    GatewayRefundEntry::KIND_UNMATCHED,
                ])
                ->whereNotNull('gateway_entry_id')
                ->get()
                ->filter(fn (GatewayRefundEntry $e) => !in_array(
                    (string) $e->gateway_entry_id, $presentIds, true,
                ));
            foreach ($staleProcessed as $staleEntry) {
                if ($entryGuarded($staleEntry)) {
                    if ($entryBlocksAbsence($staleEntry)) {
                        $blocker ??= $absenceBlocker;
                    }
                    continue;
                }
                // Absent from the complete list: proven not to
                // exist for this transaction, so fail it (a later
                // processed signal is a landing that supersedes
                // and re-flags). Present-but-dismissed entries are
                // untouched and never re-flag on replay.
                $staleEntry->update([
                    'status' => GatewayRefundEntry::STATUS_FAILED,
                    'resolution' => 'dismissed',
                    'resolved_at' => now(),
                    'source' => 'refresh',
                    'last_seen_at' => now(),
                ]);
                $selfMutatedEntryIds[] = (int) $staleEntry->id;
                if ($staleEntry->refund_id) {
                    $owner = Refund::find($staleEntry->refund_id);
                    if ($owner && $owner->status !== Refund::STATUS_PROCESSED) {
                        $this->ledger->syncRefund($owner);
                    }
                }
            }
        }

        $records = PaymentReconciliation::where('payment_id', $refund->payment_id)
            ->where('gateway', $refund->gateway)
            ->where('status', 'flagged')
            ->whereIn('reason', ['duplicate_gateway_refund', 'unclaimed_gateway_refund'])
            ->orderBy('id')
            ->get();
        foreach ($records as $record) {
            $entryId = (string) $record->gateway_reference;
            // Possible-duplicate records are never absence-closed:
            // their reference is not a gateway entry id (it never
            // appears in the list, even when the list contains the
            // signal id processed), and the delta/merge/distinct
            // adjudication is the admin's, not the sweep's. The
            // flag and its delta stay until an admin exit, on own
            // and sibling refresh alike, and block re-issue.
            if (!empty($record->payload['possible_duplicate'])) {
                $blocker ??= 'A possible-duplicate gateway refund remains '
                    . 'flagged for review (adjust the delta, merge it as the '
                    . 'same money, or confirm it distinct); re-issuing could '
                    . 'double-refund.';
                continue;
            }
            // Conflict/invalid-signal records are not gateway
            // entries: absence from the list never auto-closes
            // them (their exit is an admin dismiss), and a foreign
            // entry behind a record is never mutated here.
            if (str_contains($entryId, ':conflict:')
                || str_contains($entryId, ':negative:')) {
                continue;
            }
            if (!in_array($entryId, $presentIds, true)) {
                // Absence guards: synthetic no-id records, sibling-
                // owned records, and records/entries first seen or
                // changed during the fetch are never auto-closed;
                // they stay flagged/reserved and block re-issue.
                $guardEntry = $this->ledger->entryFor($refund->gateway, $entryId);
                $recordGuarded = str_starts_with($entryId, 'no-id:')
                    || ($record->refund_id !== null
                        && (int) $record->refund_id !== (int) $refund->id)
                    || ($guardEntry !== null && $entryGuarded($guardEntry));
                if (!$recordGuarded && $absenceSnapshot !== []) {
                    $knownRecord = $absenceSnapshot['records'][(int) $record->id] ?? null;
                    $recordGuarded = $knownRecord === null
                        || $knownRecord !== $this->recordFingerprint($record);
                }
                if ($recordGuarded) {
                    $blocker ??= $absenceBlocker;
                    continue;
                }
                if ($guardEntry !== null
                    && $guardEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                    && $guardEntry->accountedKobo() > 0
                    && $guardEntry->accountedKobo() !== $guardEntry->amountKobo()
                    && !$guardEntry->isDismissed()) {
                    // Partly accounted processed truth: absence
                    // never closes its delta exit.
                    $blocker ??= $absenceBlocker;
                    continue;
                }
                $record->update([
                    'status' => 'resolved_dismissed',
                    'resolved_at' => now(),
                    'resolution_reason' => 'Gateway entry absent from the complete gateway '
                        . 'refund list on refresh.',
                ]);
                $entry = $this->ledger->entryFor($refund->gateway, $entryId);
                if ($entry && $entry->accountedKobo() === 0
                    && $entry->payment_id !== null
                    && (int) $entry->payment_id === (int) $refund->payment_id) {
                    $entry->update([
                        'status' => GatewayRefundEntry::STATUS_FAILED,
                        'resolution' => 'dismissed',
                        'resolved_at' => now(),
                        'source' => 'refresh',
                        'last_seen_at' => now(),
                    ]);
                    $selfMutatedEntryIds[] = (int) $entry->id;
                    if ($entry->refund_id) {
                        $owner = Refund::find($entry->refund_id);
                        if ($owner) {
                            $this->ledger->syncRefund($owner);
                        }
                    }
                }
            }
        }

        // Final sweep: guarded unresolved entries absent from the
        // list block proof-of-absence even when no flagged record
        // currently points at them (synthetic processed, sibling
        // duplicate, post-fetch landing).
        if ($blocker === null && GatewayRefundLedger::tableExists()) {
            $absentGuarded = GatewayRefundEntry::where('payment_id', $refund->payment_id)
                ->where('gateway', $refund->gateway)
                ->whereNotNull('gateway_entry_id')
                ->get()
                ->filter(fn (GatewayRefundEntry $e) => !in_array(
                        (string) $e->gateway_entry_id, $presentIds, true,
                    ) && $entryGuarded($e) && $entryBlocksAbsence($e));
            if ($absentGuarded->isNotEmpty()) {
                $blocker = $absenceBlocker;
            }
        }

        return $blocker;
    }

    // ------------------------------------------------------------------
    // Webhooks (called from PaymentService after signature verification)
    // ------------------------------------------------------------------

    /**
     * Paystack refund.* events. Data shape: {id, amount (kobo), status,
     * transaction: {reference, ...}, ...}. Matched by gateway refund id,
     * falling back to transaction reference + amount on an in-flight
     * refund. Unknown/unmatched events are acked without state changes.
     */
    public function handlePaystackRefundWebhook(string $event, array $data): void
    {
        $this->transact(fn () => $this->handlePaystackRefundWebhookUnit($event, $data));
    }

    private function handlePaystackRefundWebhookUnit(string $event, array $data): void
    {
        // Entry identity beats merchant note: a known gateway entry
        // id (stored reference / ledger owner) routes to its own
        // refund even when the note names another refund, so a
        // note-vs-reference misroute parks the correct refund
        // instead of flagging a conflict on the wrong one. The note
        // identifies only entries not yet known by id.
        $refund = $this->matchRefundByEntryId(
            'paystack',
            isset($data['id']) ? (string) $data['id'] : null,
        );
        if (!$refund && isset($data['merchant_note']) && is_string($data['merchant_note'])
            && preg_match('/Refund #(\d+)/', $data['merchant_note'], $m)) {
            $refund = Refund::whereKey((int) $m[1])->where('gateway', 'paystack')->first();
        }
        $refund ??= $this->matchRefund(
            'paystack',
            isset($data['id']) ? (string) $data['id'] : null,
            $data['transaction']['reference'] ?? $data['reference'] ?? null,
            isset($data['amount']) && is_numeric($data['amount']) ? (int) $data['amount'] : null,
        );

        $outcome = match ($event) {
            'refund.processed' => 'processed',
            'refund.failed' => 'failed',
            'refund.pending' => 'processing',
            default => null,
        };

        if ($outcome === null) {
            return;
        }

        // Cross-payment foreign signal: the transaction reference
        // identifies payment B while the entry/note identifies a
        // refund on payment A. Never mutate A's refund/entry;
        // record it on B, where the ownership guard flags a
        // conflict with a dismiss exit.
        if ($refund && $this->refundIsForeignToReference(
            'paystack', $refund,
            $data['transaction']['reference'] ?? $data['reference'] ?? null,
        )) {
            $refund = null;
        }

        if (!$refund) {
            // Unmatched gateway refund signal: money may have left
            // with no local refund to attach it to. Record it in the
            // ledger as an unmatched entry on its payment and flag
            // it — never drop a processed/pending signal.
            $this->recordUnmatchedSignal(
                'paystack',
                isset($data['id']) ? (string) $data['id'] : null,
                $data['transaction']['reference'] ?? $data['reference'] ?? null,
                isset($data['amount']) && is_numeric($data['amount']) ? (int) $data['amount'] : null,
                $outcome,
                $data,
            );

            return;
        }

        $this->applyGatewayOutcome($refund, [
            'outcome' => $outcome,
            'amount_kobo' => isset($data['amount']) && is_numeric($data['amount']) ? (int) $data['amount'] : null,
            'reference' => isset($data['id']) ? (string) $data['id'] : null,
            'raw' => $data,
        ], null, 'webhook');
    }

    /**
     * Flutterwave refund events. The documented shape is less certain
     * than charge.completed, so this is deliberately defensive: only a
     * refund event whose data matches a known refund (by refund id, or
     * tx_ref + amount) with a recognised status moves state; anything
     * else is acked untouched.
     */
    public function handleFlutterwaveRefundWebhook(string $event, array $data): void
    {
        $this->transact(fn () => $this->handleFlutterwaveRefundWebhookUnit($event, $data));
    }

    private function handleFlutterwaveRefundWebhookUnit(string $event, array $data): void
    {
        if (!str_contains(strtolower($event), 'refund')) {
            return;
        }

        $amountKobo = null;
        foreach (['amount_refunded', 'amount'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                $amountKobo = PaymentService::kobo($data[$key]);
                break;
            }
        }

        $refund = $this->matchRefund(
            'flutterwave',
            isset($data['id']) ? (string) $data['id'] : null,
            $data['tx_ref'] ?? $data['reference'] ?? null,
            $amountKobo,
        );
        if (!$refund && isset($data['merchant_note']) && is_string($data['merchant_note'])
            && preg_match('/Refund #(\d+)/', $data['merchant_note'], $m)) {
            $refund = Refund::whereKey((int) $m[1])->where('gateway', 'flutterwave')->first();
        }

        $status = strtolower((string) ($data['status'] ?? ''));
        $outcome = match ($status) {
            'completed', 'successful', 'success', 'processed' => 'processed',
            'failed' => 'failed',
            'pending', 'processing' => 'processing',
            default => null,
        };

        if ($outcome === null) {
            return;
        }

        if ($refund && $this->refundIsForeignToReference(
            'flutterwave', $refund,
            $data['tx_ref'] ?? $data['reference'] ?? null,
        )) {
            $refund = null;
        }

        if (!$refund) {
            $this->recordUnmatchedSignal(
                'flutterwave',
                isset($data['id']) ? (string) $data['id'] : null,
                $data['tx_ref'] ?? $data['reference'] ?? null,
                $amountKobo,
                $outcome,
                $data,
            );

            return;
        }

        $this->applyGatewayOutcome($refund, [
            'outcome' => $outcome,
            'amount_kobo' => $amountKobo,
            'reference' => isset($data['id']) ? (string) $data['id'] : null,
            'raw' => $data,
        ], null, 'webhook');
    }

    /** True when a payment reference resolves to a different payment than the refund's. */
    private function refundIsForeignToReference(string $gateway, Refund $refund, mixed $paymentReference): bool
    {
        if (!is_string($paymentReference) || $paymentReference === '') {
            return false;
        }
        $payment = app(PaymentService::class)->findByReference($gateway, $paymentReference);

        return $payment !== null
            && (int) $payment->id !== (int) $refund->payment_id;
    }

    /**
     * An unmatched gateway refund signal (no local refund identified
     * by note, entry id, or unambiguous amount): record it as an
     * unmatched ledger entry on its payment and flag a reconciliation
     * record so it blocks further refunds until an admin adjusts or
     * dismisses it. A failed unmatched entry is recorded but does
     * not flag (no money left). Without an identifiable payment the
     * flagged record alone surfaces it.
     */
    private function recordUnmatchedSignal(
        string $gateway,
        ?string $entryId,
        ?string $paymentReference,
        ?int $amountKobo,
        string $outcome,
        array $raw,
    ): void {
        $this->transact(fn () => $this->recordUnmatchedSignalUnit(
            $gateway, $entryId, $paymentReference, $amountKobo, $outcome, $raw,
        ));
    }

    private function recordUnmatchedSignalUnit(
        string $gateway,
        ?string $entryId,
        ?string $paymentReference,
        ?int $amountKobo,
        string $outcome,
        array $raw,
    ): void {
        $payment = is_string($paymentReference) && $paymentReference !== ''
            ? app(PaymentService::class)->findByReference($gateway, $paymentReference)
            : null;
        if ($payment) {
            $this->ledger->lockPaymentGraph((int) $payment->id);
            $payment = $payment->fresh() ?? $payment;
        }
        $noteRefundId = null;
        if (isset($raw['merchant_note']) && is_string($raw['merchant_note'])
            && preg_match('/Refund #(\d+)/', $raw['merchant_note'], $m)) {
            $noteRefundId = (int) $m[1];
        }

        // Negative figure: rejected as money movement, flagged with
        // a dismiss exit, no ledger entry minted.
        if ($amountKobo !== null && $amountKobo < 0) {
            $reference = ($entryId ?? 'no-id') . ':negative:' . $amountKobo;
            PaymentReconciliation::firstOrCreate(
                [
                    'gateway' => $gateway,
                    'gateway_reference' => $reference,
                    'reason' => 'unclaimed_gateway_refund',
                ],
                [
                    'payment_id' => $payment?->id,
                    'refund_id' => null,
                    'amount' => PaymentService::naira($amountKobo),
                    'currency' => 'NGN',
                    'status' => 'flagged',
                    'payload' => [
                        'gateway_status' => $outcome === 'processed' ? 'processed' : 'pending',
                        'gateway_refund_id' => $entryId,
                        'invalid_negative_amount' => true,
                        'payment_reference' => $paymentReference,
                    ],
                ],
            );

            return;
        }

        if (!$payment) {
            // Unknown payment: flag the record alone (synthetic
            // identity for no-id signals so replays dedupe). A later
            // signal identifying the payment re-flags it there.
            $knownEntry = $entryId !== null
                ? $this->ledger->entryFor($gateway, $entryId) : null;
            if ($knownEntry && ($knownEntry->payment_id !== null
                    || $knownEntry->refund_id !== null)) {
                // Entry belongs to a known payment/refund but this
                // signal's payment is unknown/foreign: flag a
                // conflict record (dismiss exit), never mutate or
                // steal the owner's entry/record.
                if ($outcome !== 'failed'
                    || $knownEntry->status === GatewayRefundEntry::STATUS_PROCESSED) {
                    PaymentReconciliation::firstOrCreate(
                        [
                            'gateway' => $gateway,
                            'gateway_reference' => $entryId . ':conflict:unknown:'
                                . sha1((string) $paymentReference),
                            'reason' => 'unclaimed_gateway_refund',
                        ],
                        [
                            'payment_id' => null,
                            'refund_id' => null,
                            'amount' => PaymentService::naira($amountKobo ?? 0),
                            'currency' => 'NGN',
                            'status' => 'flagged',
                            'payload' => [
                                'gateway_status' => $outcome === 'processed' ? 'processed' : 'pending',
                                'gateway_refund_id' => $entryId,
                                'payment_reference' => $paymentReference,
                                'conflicting_refund_id' => $knownEntry->refund_id,
                                'conflicting_payment_id' => $knownEntry->payment_id,
                                'foreign_entry_conflict' => true,
                            ],
                        ],
                    );
                }

                return;
            }
            if ($outcome !== 'failed') {
                // Identity excludes amount (correction/landing is
                // the same entry); note + stable ref distinguish.
                $unknownStableRef = $this->ledger->stableRefFromRaw(
                    $raw, null, $paymentReference,
                );
                $reference = $entryId ?? ('no-id:' . sha1(json_encode([
                    $gateway, $paymentReference, $noteRefundId,
                    $unknownStableRef,
                    $unknownStableRef === null
                        ? $this->ledger->merchantNoteText($raw) : null,
                ])));
                $record = PaymentReconciliation::firstOrCreate(
                    [
                        'gateway' => $gateway,
                        'gateway_reference' => $reference,
                        'reason' => 'unclaimed_gateway_refund',
                    ],
                    [
                        'payment_id' => null,
                        'refund_id' => null,
                        'amount' => PaymentService::naira($amountKobo ?? 0),
                        'currency' => 'NGN',
                        'status' => 'flagged',
                        'payload' => [
                            'gateway_status' => $outcome === 'processed' ? 'processed' : 'pending',
                            'gateway_refund_id' => $entryId,
                            'payment_reference' => $paymentReference,
                            'merchant_note_refund_id' => $noteRefundId,
                            'merchant_note' => $this->ledger->merchantNoteText($raw),
                            'stable_ref' => $this->ledger->stableRefFromRaw($raw, null, $paymentReference),
                        ],
                    ],
                );
                $signalStatus = $outcome === 'processed' ? 'processed' : 'pending';
                $changed = PaymentService::kobo($record->amount ?? 0) !== ($amountKobo ?? 0)
                    || ($record->payload['gateway_status'] ?? null) !== $signalStatus;
                if (!$record->wasRecentlyCreated && $record->payment_id === null
                    && ($record->status === 'flagged' || $changed)) {
                    $record->update([
                        'amount' => PaymentService::naira($amountKobo ?? 0),
                        'status' => 'flagged',
                        'resolved_by' => $record->status === 'flagged' ? $record->resolved_by : null,
                        'resolved_at' => $record->status === 'flagged' ? $record->resolved_at : null,
                        'resolution_reason' => $record->status === 'flagged' ? $record->resolution_reason : null,
                        'payload' => array_merge($record->payload ?? [], [
                            'gateway_status' => $signalStatus,
                        ]),
                    ]);
                }
            }

            return;
        }

        // Routing recheck UNDER the graph lock: the unmatched
        // decision was read before this unit locked (webhook
        // routing), and an adjust/accept may have landed first,
        // attaching this entry to its adjustment/owner refund on
        // this payment. Entry identity beats the stale unmatched
        // decision — route to the owner so a correction keeps its
        // delta-only exit instead of stranding as a conflict with
        // only a dismiss. A no-id signal likewise matches a
        // retained adjusted identity. Foreign entries (other
        // payment) fall through to the conflict path untouched.
        $ledgerOutcome = match ($outcome) {
            'processed' => GatewayRefundEntry::STATUS_PROCESSED,
            'failed' => GatewayRefundEntry::STATUS_FAILED,
            default => GatewayRefundEntry::STATUS_PENDING,
        };
        // Possible-duplicate -> failed: reconcile the flag before
        // any entry routing/recording, so no failed entry is minted
        // against the accounted money and no exit is poisoned.
        if ($outcome === 'failed'
            && $this->reconcilePossibleDuplicateFailed(
                $payment, $gateway, $entryId, $amountKobo, $raw,
                $noteRefundId,
            ) !== null) {
            return;
        }
        $knownEntry = $entryId !== null
            ? $this->ledger->entryFor($gateway, $entryId)
            : $this->ledger->findRetainedNoIdEntry([
                'gateway' => $gateway,
                'note_refund_id' => $noteRefundId,
                'payment_reference' => $paymentReference,
                'raw' => $raw,
            ], $payment, $ledgerOutcome, $amountKobo);
        if ($knownEntry && $knownEntry->refund_id !== null
            && $knownEntry->payment_id !== null
            && (int) $knownEntry->payment_id === (int) $payment->id) {
            $owner = Refund::whereKey($knownEntry->refund_id)
                ->where('gateway', $gateway)->first();
            if ($owner && (int) $owner->payment_id === (int) $payment->id) {
                $this->applyGatewayOutcome($owner, [
                    'outcome' => $outcome,
                    'amount_kobo' => $amountKobo,
                    'reference' => (string) $knownEntry->gateway_entry_id,
                    'raw' => $raw,
                ], null, 'webhook');

                return;
            }
        }

        // Possible duplicate of accounted money: a signal carrying
        // a real gateway id where accounting holds a manual/no-id
        // entry (no-id -> id, manual -> gateway), a no-id replay
        // whose evidence distinguishes it from the accounted entry
        // (or all changed) so retained matching could not prove
        // identity, or — symmetrically — a no-id signal after an
        // id-accounted entry (id -> no-id). Never mint a second
        // full-amount entry: flag delta/merge/distinct exits.
        // Suspect selection prefers evidence overlap over exact
        // amount. A no-id signal that compatibly lands an
        // unmatched entry is that entry's landing, not a possible
        // duplicate.
        if ($outcome !== 'failed' && $amountKobo !== null && $amountKobo >= 0) {
            $possibleCandidate = $this->ledger
                ->findPossibleDuplicateCandidate(
                    $gateway, $payment, $amountKobo,
                    $this->ledger->evidenceFromSignal([
                        'raw' => $raw, 'entry_id' => $entryId,
                        'note_refund_id' => $noteRefundId,
                    ], $payment),
                    includeStrongIdentity: $entryId === null,
                );
            if ($possibleCandidate) {
                $compatibleUnmatched = $entryId === null
                    ? $this->ledger->findNoIdCandidate([
                        'gateway' => $gateway,
                        'note_refund_id' => $noteRefundId,
                        'payment_reference' => $paymentReference,
                        'raw' => $raw,
                    ], $payment, $ledgerOutcome, $amountKobo)
                    : null;
                $landsUnmatched = $compatibleUnmatched !== null
                    && $compatibleUnmatched->refund_id === null;
                $knownById = $entryId !== null
                    && $this->ledger->entryFor($gateway, $entryId) !== null;
                if (!$landsUnmatched && !$knownById) {
                    $this->flagPossibleDuplicate(
                        null, $payment, $gateway, $entryId,
                        $amountKobo, $outcome, $raw,
                        $possibleCandidate, null,
                    );

                    return;
                }
            }
        }

        $recorded = $this->ledger->recordSignal([
            'refund' => null,
            'payment' => $payment,
            'payment_reference' => $paymentReference,
            'gateway' => $gateway,
            'entry_id' => $entryId,
            'note_refund_id' => $noteRefundId,
            'outcome' => $outcome,
            'amount_kobo' => $amountKobo ?? 0,
            'source' => 'webhook',
            'kind' => GatewayRefundEntry::KIND_UNMATCHED,
            'raw' => $raw,
        ]);
        $entry = $recorded['entry'];
        if (!empty($recorded['conflict'])) {
            // Foreign entry: owner's entry/record untouched; flag
            // a conflict on THIS payment with a dismiss exit so
            // this payment is blocked, never silently mutated, and
            // the owner is never stranded by a stolen record.
            $conflictReference = (string) $entry->gateway_entry_id
                . ':conflict:payment:' . $payment->id;
            if ($this->conflictDismissedIdentical(
                $gateway, $conflictReference, 'unclaimed_gateway_refund',
                $amountKobo ?? 0,
                $outcome === 'processed' ? 'processed' : 'pending',
            )) {
                return; // Dismissal sticky on identical replay.
            }
            $conflict = PaymentReconciliation::firstOrCreate(
                [
                    'gateway' => $gateway,
                    'gateway_reference' => $conflictReference,
                    'reason' => 'unclaimed_gateway_refund',
                ],
                [
                    'payment_id' => $payment->id,
                    'refund_id' => null,
                    'amount' => PaymentService::naira($amountKobo ?? 0),
                    'currency' => $payment->currency ?: 'NGN',
                    'status' => 'flagged',
                    'payload' => [
                        'gateway_status' => $outcome === 'processed' ? 'processed' : 'pending',
                        'gateway_refund_id' => (string) $entry->gateway_entry_id,
                        'conflicting_refund_id' => $entry->refund_id,
                        'conflicting_payment_id' => $entry->payment_id,
                        'foreign_entry_conflict' => true,
                    ],
                ],
            );
            if (!$conflict->wasRecentlyCreated) {
                $conflict->update([
                    'payment_id' => $payment->id,
                    'refund_id' => null,
                    'amount' => PaymentService::naira($amountKobo ?? 0),
                    'status' => 'flagged',
                    'resolved_by' => null,
                    'resolved_at' => null,
                    'resolution_reason' => null,
                    'payload' => array_merge($conflict->payload ?? [], [
                        'gateway_status' => $outcome === 'processed' ? 'processed' : 'pending',
                        'gateway_refund_id' => (string) $entry->gateway_entry_id,
                        'conflicting_refund_id' => $entry->refund_id,
                        'conflicting_payment_id' => $entry->payment_id,
                        'foreign_entry_conflict' => true,
                    ]),
                ]);
            }

            return;
        }
        // Synthetic no-id identity lives on the entry; the record
        // references it so adjust/dismiss reach the entry.
        $reference = (string) $entry->gateway_entry_id;

        if ($outcome === 'failed'
            && $entry->status !== GatewayRefundEntry::STATUS_PROCESSED) {
            // Definitively failed: no money left, close the record
            // and release the reservation.
            PaymentReconciliation::where('gateway', $gateway)
                ->where('payment_id', $payment->id)
                ->where('gateway_reference', $reference)
                ->where('reason', 'unclaimed_gateway_refund')
                ->where('status', 'flagged')
                ->update([
                    'status' => 'resolved_dismissed',
                    'resolved_at' => now(),
                    'resolution_reason' => 'Unmatched gateway entry reported failed; no money left for it.',
                ]);

            return;
        }

        // Processed/pending (including a failed signal contradicted
        // by a processed entry — money left, stays resolvable), a
        // dismissed entry whose amount/status changed, and the
        // unknown->known payment transition all flag/re-flag with
        // an adjust/dismiss exit. A same-amount/status replay of a
        // dismissed entry stays dismissed.
        if ($entryId === null) {
            // Merge an earlier unknown-payment no-id record for the
            // same payment reference/amount into this identity.
            $unknown = PaymentReconciliation::where('gateway', $gateway)
                ->where('reason', 'unclaimed_gateway_refund')
                ->whereNull('payment_id')
                ->get()
                ->first(function (PaymentReconciliation $r) use ($paymentReference, $entry, $raw, $payment, $noteRefundId) {
                    $recordStable = $r->payload['stable_ref'] ?? null;
                    $signalStable = $this->ledger->stableRefFromRaw($raw, $payment, $paymentReference);
                    // Same stable ref merges unknown -> known even
                    // though the payment reference itself changed.
                    if (($r->payload['payment_reference'] ?? null) !== $paymentReference
                        && !($recordStable !== null && $recordStable === $signalStable)) {
                        return false;
                    }
                    if ($recordStable !== null && $signalStable !== null
                        && $recordStable !== $signalStable) {
                        return false;
                    }
                    $recordNote = $r->payload['merchant_note_refund_id'] ?? null;
                    if ($recordNote !== null && $noteRefundId !== null
                        && (int) $recordNote !== (int) $noteRefundId) {
                        return false;
                    }
                    // Distinct note text is distinct money (unless a
                    // matching stable ref proves one identity).
                    $recordNoteText = $r->payload['merchant_note'] ?? null;
                    $signalNoteText = $this->ledger->merchantNoteText($raw);
                    if (!($recordStable !== null && $recordStable === $signalStable)
                        && $recordNoteText !== null && $signalNoteText !== null
                        && $recordNoteText !== $signalNoteText) {
                        return false;
                    }

                    return true;
                });
            if ($unknown && !PaymentReconciliation::where('gateway', $gateway)
                ->where('gateway_reference', $reference)
                ->where('reason', 'unclaimed_gateway_refund')
                ->exists()) {
                $unknown->update(['gateway_reference' => $reference]);
            }
        }
        $record = PaymentReconciliation::firstOrCreate(
            [
                'gateway' => $gateway,
                'gateway_reference' => $reference,
                'reason' => 'unclaimed_gateway_refund',
            ],
            [
                'payment_id' => $payment->id,
                'refund_id' => null,
                'amount' => PaymentService::naira($entry->status === GatewayRefundEntry::STATUS_PENDING ? $entry->maxPendingKobo() : $entry->amountKobo()),
                'currency' => $payment->currency ?: 'NGN',
                'status' => 'flagged',
                'payload' => [
                    'gateway_status' => $entry->status,
                    'gateway_refund_id' => $reference,
                    'accounted_amount' => PaymentService::naira($entry->accountedKobo()),
                ],
            ],
        );
        if ($record->payment_id !== null
            && (int) $record->payment_id !== (int) $payment->id) {
            // Record reference owned by another payment: never
            // steal it; the entry on this payment keeps its own
            // conflict-flagged exit via a distinct record.
            PaymentReconciliation::firstOrCreate(
                [
                    'gateway' => $gateway,
                    'gateway_reference' => $reference . ':conflict:payment:' . $payment->id,
                    'reason' => 'unclaimed_gateway_refund',
                ],
                [
                    'payment_id' => $payment->id,
                    'refund_id' => null,
                    'amount' => PaymentService::naira($entry->status === GatewayRefundEntry::STATUS_PENDING ? $entry->maxPendingKobo() : $entry->amountKobo()),
                    'currency' => $payment->currency ?: 'NGN',
                    'status' => 'flagged',
                    'payload' => [
                        'gateway_status' => $entry->status,
                        'gateway_refund_id' => $reference,
                        'conflicting_payment_id' => (int) $record->payment_id,
                        'foreign_entry_conflict' => true,
                    ],
                ],
            );

            return;
        }
        $reopen = $recorded['superseded_resolution']
            || $recorded['landed'] || $recorded['amount_changed']
            || ($recorded['status_changed'] ?? false)
            || $recorded['created']
            || $record->payment_id === null;
        if (!$record->wasRecentlyCreated
            && ($record->status === 'flagged' || $reopen)
            && !$entry->isDismissed()) {
            $record->update([
                'payment_id' => $payment->id,
                'refund_id' => null,
                'amount' => PaymentService::naira($entry->status === GatewayRefundEntry::STATUS_PENDING ? $entry->maxPendingKobo() : $entry->amountKobo()),
                'status' => 'flagged',
                'resolved_by' => $record->status === 'flagged' ? $record->resolved_by : null,
                'resolved_at' => $record->status === 'flagged' ? $record->resolved_at : null,
                'resolution_reason' => $record->status === 'flagged' ? $record->resolution_reason : null,
                'payload' => array_merge($record->payload ?? [], [
                    'gateway_status' => $entry->status,
                    'gateway_refund_id' => $reference,
                    'accounted_amount' => PaymentService::naira($entry->accountedKobo()),
                ]),
            ]);
        }
    }

    /** Refund owning a gateway entry id, by stored reference or ledger. */
    private function matchRefundByEntryId(string $gateway, ?string $entryId): ?Refund
    {
        if ($entryId === null || $entryId === '') {
            return null;
        }
        $byReference = Refund::where('gateway', $gateway)
            ->where('gateway_refund_reference', $entryId)
            ->first();
        if ($byReference) {
            return $byReference;
        }
        $ledgerEntry = $this->ledger->entryFor($gateway, $entryId);
        if ($ledgerEntry && $ledgerEntry->refund_id !== null) {
            return Refund::whereKey($ledgerEntry->refund_id)
                ->where('gateway', $gateway)->first();
        }

        return null;
    }

    private function matchRefund(
        string $gateway,
        ?string $gatewayRefundReference,
        ?string $paymentReference,
        ?int $amountKobo,
    ): ?Refund {
        $byEntryId = $this->matchRefundByEntryId($gateway, $gatewayRefundReference);
        if ($byEntryId) {
            return $byEntryId;
        }

        if (!is_string($paymentReference) || $paymentReference === '' || $amountKobo === null) {
            return null;
        }

        // Includes superseded (previous) gateway references.
        $payment = app(PaymentService::class)->findByReference($gateway, $paymentReference);
        if (!$payment) {
            return null;
        }

        // Only an in-flight refund can be adopted from a webhook; a
        // merely requested refund has not been sent to the gateway.
        $candidates = Refund::where('payment_id', $payment->id)
            ->whereIn('status', [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING])
            ->orderBy('id')
            ->get();

        // No-note attribution is never guessed: adopt only an
        // exact-amount in-flight refund when no other refund on the
        // payment (in-flight or settled) has the same amount. A
        // mismatched or ambiguous signal flags as unclaimed with an
        // adjust/dismiss exit instead of settling/parking a guessed
        // refund.
        $exact = $candidates->filter(
            fn (Refund $r) => PaymentService::kobo($r->amount) === $amountKobo,
        );
        if ($exact->count() === 1) {
            $sameAmountSiblings = Refund::where('payment_id', $payment->id)
                ->whereKeyNot($exact->first()->id)
                ->get()
                ->contains(fn (Refund $r) => PaymentService::kobo($r->amount) === $amountKobo);
            if (!$sameAmountSiblings) {
                return $exact->first();
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Outcome application (exactly-once accounting)
    // ------------------------------------------------------------------

    /**
     * Normalize a gateway refund payload.
     *
     * @return array{outcome: string, amount_kobo: ?int, reference: ?string, raw: array}
     */
    private function normalizeGatewayRefund(string $gateway, array $data): array
    {
        $status = strtolower((string) ($data['status'] ?? ''));

        if ($gateway === 'paystack') {
            return [
                'outcome' => match ($status) {
                    'processed', 'success', 'successful' => 'processed',
                    'failed' => 'failed',
                    default => 'processing',
                },
                'amount_kobo' => isset($data['amount']) && is_numeric($data['amount'])
                    ? (int) $data['amount']
                    : null,
                'reference' => isset($data['id']) ? (string) $data['id'] : null,
                'raw' => $data,
            ];
        }

        $amountKobo = null;
        foreach (['amount_refunded', 'amount'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                $amountKobo = PaymentService::kobo($data[$key]);
                break;
            }
        }

        return [
            // No explicit terminal status from Flutterwave means
            // unconfirmed: processing, never claim processed early.
            'outcome' => match ($status) {
                'completed', 'successful', 'success', 'processed' => 'processed',
                'failed' => 'failed',
                default => 'processing',
            },
            'amount_kobo' => $amountKobo,
            'reference' => isset($data['id']) ? (string) $data['id'] : null,
            'raw' => $data,
        ];
    }

    /**
     * Gateway signal for an already-settled (processed) refund. The
     * signal has already been recorded in the per-entry ledger by
     * applyGatewayOutcome(); this decides the refund-level state from
     * ledger sums. Replays of a settled/accounted entry are no-ops.
     * Anything else is flagged, never dropped:
     *  - processed correction on the original entry: only that entry
     *    changed; the gateway total is the processed-entry SUM, so a
     *    duplicate component is never overwritten by a correction;
     *  - processed duplicate entry (or a duplicate amount change, or
     *    a dismissed duplicate landing): the sum grows/shrinks by
     *    that entry alone and re-flags;
     *  - pending duplicate: flagged and reserved, settled accounting
     *    and the processed total untouched;
     *  - pending/failed contradicting the original entry: flagged
     *    record only. A failed duplicate closes its record.
     *
     * @return array{refund: Refund, gateway_error: ?string}
     */
    private function applySignalAfterProcessed(
        Refund $current,
        array $gateway,
        ?int $actorId,
        string $source,
        array $recorded,
    ): array {
        $entry = $recorded['entry'];
        $accountedKobo = PaymentService::kobo($current->amount);

        if ($gateway['outcome'] === 'processed') {
            $totals = $this->ledger->totals($current);
            $isReplay = !$recorded['created'] && !$recorded['landed']
                && !$recorded['amount_changed']
                && !$recorded['superseded_resolution'];
            if ($isReplay
                && ($entry->accountedKobo() === $entry->amountKobo()
                    || $entry->resolution !== null)) {
                return ['refund' => $current, 'gateway_error' => null];
            }
            if (!$current->hasLedgerProcessedDiscrepancy()
                && $totals['processed'] === $totals['accounted']) {
                $this->ledger->syncRefund($current);

                return ['refund' => $current->fresh() ?? $current, 'gateway_error' => null];
            }

            $totalKobo = $totals['processed'];
            $isDuplicate = !$entry->isOriginal();
            $updated = DB::transaction(function () use (
                $current, $gateway, $actorId, $entry, $totalKobo,
                $accountedKobo, $isDuplicate, $recorded,
            ) {
                $locked = Refund::whereKey($current->id)->lockForUpdate()->first() ?? $current;
                if ($locked->status !== Refund::STATUS_PROCESSED) {
                    return $locked->fresh();
                }
                $locked->update([
                    'resolution' => null,
                    'gateway_processed_confirmed_at' => now(),
                    'gateway_response' => $gateway['raw'],
                    'failure_reason' => 'Gateway corrected the processed total for this refund to NGN '
                        . PaymentService::naira($totalKobo)
                        . ' (accounted NGN ' . PaymentService::naira($accountedKobo)
                        . '). Further refunds on this payment are blocked until an admin '
                        . 'accepts the gateway total or dismisses the correction with proof.',
                ]);
                $this->ledger->syncRefund($locked);
                $this->flagRefundReconciliation(
                    $locked,
                    $isDuplicate ? 'duplicate_gateway_refund' : 'refund_amount_correction',
                    $isDuplicate
                        ? (string) $entry->gateway_entry_id
                        : (($entry->gateway_entry_id ?? ('refund-' . $locked->id))
                            . ':correction:' . $accountedKobo . '->' . $totalKobo),
                    $isDuplicate
                        ? $entry->amountKobo()
                        : $totalKobo - $accountedKobo,
                    [
                        'gateway_status' => 'processed',
                        'gateway_refund_id' => $entry->gateway_entry_id,
                        'accounted_amount' => PaymentService::naira($accountedKobo),
                        'gateway_total' => PaymentService::naira($totalKobo),
                    ],
                    $actorId,
                    reopenResolved: $recorded['superseded_resolution']
                        || $recorded['landed'] || $recorded['amount_changed']
                        || ($recorded['status_changed'] ?? false),
                );
                $this->audit('refund.post_settlement_correction', $locked, $actorId, [
                    'accounted_amount' => PaymentService::naira($accountedKobo),
                    'gateway_total' => PaymentService::naira($totalKobo),
                    'correction_reason' => $isDuplicate
                        ? 'duplicate_gateway_refund' : 'refund_amount_correction',
                ]);

                return $locked->fresh();
            });

            return ['refund' => $updated, 'gateway_error' => $updated->failure_reason];
        }

        if ($gateway['outcome'] === 'failed' && !$entry->isOriginal()) {
            // Duplicate entry definitively failed: no money left for
            // it; close its record and release its reservation.
            if ($entry->status === GatewayRefundEntry::STATUS_PROCESSED) {
                if ($entry->isDismissed()) {
                    // Failed signal confirms the dismissal proof.
                    return ['refund' => $current, 'gateway_error' => null];
                }
                // Contradicted by the processed entry: money left.
                $this->flagRefundReconciliation(
                    $current,
                    'duplicate_gateway_refund',
                    (string) $entry->gateway_entry_id,
                    $entry->amountKobo(),
                    [
                        'gateway_status' => 'processed',
                        'gateway_refund_id' => $entry->gateway_entry_id,
                        'accounted_amount' => PaymentService::naira($accountedKobo),
                    ],
                    $actorId,
                    reopenResolved: true,
                );

                return [
                    'refund' => $current->fresh() ?? $current,
                    'gateway_error' => 'A duplicate gateway refund for this refund has been flagged for review.',
                ];
            }
            PaymentReconciliation::where('gateway', $current->gateway)
                ->where('gateway_reference', (string) $entry->gateway_entry_id)
                ->where('reason', 'duplicate_gateway_refund')
                ->where('status', 'flagged')
                ->update([
                    'status' => 'resolved_dismissed',
                    'resolved_at' => now(),
                    'resolution_reason' => 'Duplicate gateway entry reported failed; no money left for it.',
                ]);
            $this->ledger->syncRefund($current);
            $this->audit('refund.duplicate_entry_failed', $current, $actorId);

            return ['refund' => $current->fresh() ?? $current, 'gateway_error' => null];
        }

        if ($gateway['outcome'] === 'processing' && !$entry->isOriginal()) {
            // Pending duplicate on a settled refund: reserve and flag
            // it; the processed total and accounting do not move, and
            // accepting any processed correction never settles it.
            if ($entry->resolution === 'dismissed'
                && !$recorded['superseded_resolution']) {
                return ['refund' => $current, 'gateway_error' => null];
            }
            $this->flagRefundReconciliation(
                $current,
                'duplicate_gateway_refund',
                (string) $entry->gateway_entry_id,
                $entry->maxPendingKobo(),
                [
                    'gateway_status' => 'pending',
                    'gateway_refund_id' => $entry->gateway_entry_id,
                    'accounted_amount' => PaymentService::naira($accountedKobo),
                ],
                $actorId,
                reopenResolved: $recorded['superseded_resolution']
                    || ($recorded['status_changed'] ?? false)
                    || $recorded['created'],
            );
            $this->ledger->syncRefund($current);
            $this->audit('refund.duplicate_pending_after_processed', $current, $actorId);

            return [
                'refund' => $current->fresh() ?? $current,
                'gateway_error' => 'A duplicate gateway refund for this refund is pending and has been flagged for review.',
            ];
        }

        // Pending/failed signal contradicting the original entry.
        $signalKobo = $gateway['amount_kobo'];
        $contradicts = $signalKobo !== null && $signalKobo !== $entry->amountKobo();
        if (!$contradicts) {
            $this->audit('refund.' . $gateway['outcome'] . '_after_processed', $current, $actorId);

            return ['refund' => $current, 'gateway_error' => null];
        }
        $this->flagRefundReconciliation(
            $current,
            'refund_signal_after_processed',
            ($entry->gateway_entry_id ?? ('refund-' . $current->id))
                . ':' . $gateway['outcome'] . ':' . ($signalKobo ?? 0),
            ($signalKobo ?? $accountedKobo) - $accountedKobo,
            [
                'gateway_status' => $gateway['outcome'],
                'gateway_refund_id' => $entry->gateway_entry_id,
                'accounted_amount' => PaymentService::naira($accountedKobo),
                'signal_amount' => $signalKobo === null
                    ? null : PaymentService::naira($signalKobo),
            ],
            $actorId,
        );
        $this->audit('refund.signal_after_processed_flagged', $current, $actorId, [
            'signal_outcome' => $gateway['outcome'],
        ]);

        return [
            'refund' => $current->fresh() ?? $current,
            'gateway_error' => 'Gateway sent a ' . $gateway['outcome']
                . ' signal contradicting this settled refund; it has been flagged for review.',
        ];
    }

    /**
     * Apply one gateway signal. The signal is recorded in the
     * per-entry ledger first (original / duplicate / unmatched
     * composition lives there); refund-level transitions then follow
     * from ledger sums, so corrections, duplicates, pending
     * duplicates and resolved landings compose instead of overwriting
     * a scalar total.
     *
     * @param  array{outcome: string, amount_kobo: ?int, reference: ?string, raw: array}  $gateway
     * @return array{refund: Refund, gateway_error: ?string}
     */
    private function applyGatewayOutcome(Refund $refund, array $gateway, ?int $actorId, string $source, ?string $claimToken = null): array
    {
        // One graph-locked money unit per signal: ledger recording,
        // refund transition, flagging and accounting serialize
        // against dismiss/adjust/accept/manual-confirm on this
        // payment; deadlock/unique races retry whole with fresh
        // reads. Gateway HTTP never happens inside this unit.
        return $this->transact(fn () => $this->applyGatewayOutcomeUnit(
            $refund, $gateway, $actorId, $source, $claimToken,
        ));
    }

    private function applyGatewayOutcomeUnit(Refund $refund, array $gateway, ?int $actorId, string $source, ?string $claimToken = null): array
    {
        $this->lockGraphForRefund($refund);
        $current = $refund->fresh() ?? $refund;

        // Routing recheck UNDER the graph lock: routing (entry id /
        // merchant note / exact amount) was read before this unit
        // locked, and an adjust/accept may have landed first,
        // attaching this entry to another refund on the SAME
        // payment. Entry identity beats the stale routing — reroute
        // to the owner so a correction delta keeps its exit instead
        // of stranding as a conflict on the wrong refund. Foreign
        // entries (other payment) and claim-token POST responses
        // keep the existing conflict/superseded handling.
        if ($claimToken === null) {
            $rerouteReference = $gateway['reference'] !== null
                ? (string) $gateway['reference'] : null;
            $rerouteEntry = $rerouteReference !== null
                ? $this->ledger->entryFor($current->gateway, $rerouteReference)
                : null;
            if ($rerouteEntry === null && $rerouteReference === null) {
                $paymentForRetained = $current->payment()->first();
                if ($paymentForRetained) {
                    $noteIdForRetained = null;
                    if (isset($gateway['raw']['merchant_note'])
                        && is_string($gateway['raw']['merchant_note'])
                        && preg_match('/Refund #(\d+)/', $gateway['raw']['merchant_note'], $m)) {
                        $noteIdForRetained = (int) $m[1];
                    }
                    $rerouteEntry = $this->ledger->findRetainedNoIdEntry([
                        'gateway' => $current->gateway,
                        'note_refund_id' => $noteIdForRetained,
                        'raw' => is_array($gateway['raw'] ?? null)
                            ? $gateway['raw'] : [],
                    ], $paymentForRetained, match ($gateway['outcome']) {
                        'processed' => GatewayRefundEntry::STATUS_PROCESSED,
                        'failed' => GatewayRefundEntry::STATUS_FAILED,
                        default => GatewayRefundEntry::STATUS_PENDING,
                    }, $gateway['amount_kobo'] ?? null);
                    if ($rerouteEntry !== null) {
                        $gateway['reference'] = (string) $rerouteEntry->gateway_entry_id;
                    }
                }
            }
            if ($rerouteEntry !== null
                && $rerouteEntry->refund_id !== null
                && (int) $rerouteEntry->refund_id !== (int) $current->id
                && $rerouteEntry->payment_id !== null
                && (int) $rerouteEntry->payment_id === (int) $current->payment_id) {
                $owner = Refund::whereKey($rerouteEntry->refund_id)
                    ->where('gateway', $current->gateway)->first();
                if ($owner && (int) $owner->payment_id === (int) $current->payment_id) {
                    return $this->applyGatewayOutcome(
                        $owner, $gateway, $actorId, $source,
                    );
                }
            }
        }

        // Possible-duplicate composition guard, before any entry
        // is recorded or any refund settles: a signal already
        // flagged as a possible duplicate (webhook, refresh match
        // or sibling signal, single-fetch poll) updates that single
        // flag and blocks — it never settles a sibling, mints a
        // duplicate entry, or double-accounts. A failed signal
        // reconciles the flag truthfully (see
        // reconcilePossibleDuplicateFailed).
        if ($claimToken === null
            && ($gateway['amount_kobo'] ?? null) !== null
            && $gateway['amount_kobo'] >= 0) {
            $paymentForGuard = $current->payment()->first();
            $guardReference = ($gateway['reference'] ?? null) !== null
                ? (string) $gateway['reference'] : null;
            $guardRaw = is_array($gateway['raw'] ?? null) ? $gateway['raw'] : [];
            if ($paymentForGuard && $gateway['outcome'] === 'failed') {
                $reconciled = $this->reconcilePossibleDuplicateFailed(
                    $paymentForGuard, $current->gateway, $guardReference,
                    $gateway['amount_kobo'], $guardRaw, (int) $current->id,
                );
                if ($reconciled !== null) {
                    return [
                        'refund' => $current->fresh() ?? $current,
                        'gateway_error' => $reconciled === 'contradicted'
                            ? 'A possible-duplicate gateway refund reported '
                                . 'processed was later reported failed; it remains '
                                . 'flagged for review (adjust the delta, merge it '
                                . 'as the same money, or confirm it is distinct).'
                            : 'This possible-duplicate gateway refund was '
                                . 'reported failed, so no money left for it and '
                                . 'its flag has been closed; this refund was not '
                                . 'settled by it.',
                    ];
                }
            }
            if ($paymentForGuard
                && in_array($gateway['outcome'], ['processed', 'processing'], true)
                && $guardReference !== null
                && $this->ledger->entryFor($current->gateway, $guardReference) === null) {
                $existingPossible = $this->findPossibleDuplicateRecord(
                    $paymentForGuard, $current->gateway, $guardReference,
                );
                if ($existingPossible !== null) {
                    $candidate = GatewayRefundEntry::whereKey(
                        (int) ($existingPossible->payload['possible_duplicate_of_entry_id'] ?? 0)
                    )->lockForUpdate()->first();
                    if ($candidate) {
                        $this->flagPossibleDuplicate(
                            $existingPossible->refund_id
                                ? Refund::find($existingPossible->refund_id) : null,
                            $paymentForGuard, $current->gateway,
                            $guardReference, $gateway['amount_kobo'],
                            $gateway['outcome'], $guardRaw,
                            $candidate, $actorId,
                        );
                    }

                    return [
                        'refund' => $current->fresh() ?? $current,
                        'gateway_error' => 'This gateway refund may duplicate money '
                            . 'already accounted on this payment; it remains flagged '
                            . 'for review (adjust the delta, merge it as the same '
                            . 'money, or confirm it is distinct) and did not settle '
                            . 'this refund.',
                    ];
                }
            }
        }

        // Manual/no-id -> gateway transition on a settled refund:
        // a first gateway-identified signal naming this refund,
        // whose accounted original has only a weak identity, may
        // merely re-report the manual/no-id money. Flag it as a
        // possible duplicate (delta/merge/distinct) instead of
        // recording a duplicate entry that accept would
        // double-account. A settled original with a real gateway
        // id makes a new id genuinely distinct duplicate money.
        if ($claimToken === null
            && $current->status === Refund::STATUS_PROCESSED
            && in_array($gateway['outcome'], ['processed', 'processing'], true)
            && (($gateway['reference'] ?? null) === null
                || ((string) $gateway['reference']
                    !== (string) ($current->gateway_refund_reference ?? '')
                    && $this->ledger->entryFor(
                        $current->gateway, (string) $gateway['reference'],
                    ) === null))
            && ($gateway['amount_kobo'] ?? null) !== null
            && $gateway['amount_kobo'] >= 0) {
            $paymentForPossible = $current->payment()->first();
            // A no-id signal is symmetric (id -> no-id): accounted
            // entries with a real gateway id are suspects too. An
            // id signal keeps the weak-identity suspect set (a new
            // id beside an id-accounted entry is distinct money).
            $possibleCandidate = $paymentForPossible
                ? $this->ledger->findPossibleDuplicateCandidate(
                    $current->gateway, $paymentForPossible,
                    $gateway['amount_kobo'],
                    $this->ledger->evidenceFromSignal([
                        'raw' => is_array($gateway['raw'] ?? null)
                            ? $gateway['raw'] : [],
                        'entry_id' => ($gateway['reference'] ?? null) !== null
                            ? (string) $gateway['reference'] : null,
                        'note_refund_id' => (int) $current->id,
                    ], $paymentForPossible),
                    includeStrongIdentity: ($gateway['reference'] ?? null) === null,
                ) : null;
            if ($possibleCandidate) {
                $this->flagPossibleDuplicate(
                    $current, $paymentForPossible, $current->gateway,
                    ($gateway['reference'] ?? null) !== null
                        ? (string) $gateway['reference'] : null,
                    $gateway['amount_kobo'], $gateway['outcome'],
                    is_array($gateway['raw'] ?? null) ? $gateway['raw'] : [],
                    $possibleCandidate, $actorId,
                );

                return [
                    'refund' => $current->fresh() ?? $current,
                    'gateway_error' => 'This gateway refund may duplicate money already '
                        . 'accounted on this payment; it has been flagged for review '
                        . '(adjust the delta, merge it as the same money, or confirm '
                        . 'it is distinct).',
                ];
            }
        }

        $this->ledger->ensureOriginalEntry($current);
        // Parked state BEFORE this signal: recording a first
        // processed original entry must not make a normal settle
        // look parked.
        $wasParked = $current->isParkedMismatch();

        $reference = $gateway['reference'] !== null
            ? (string) $gateway['reference'] : null;
        $storedReference = $current->gateway_refund_reference !== null
            ? (string) $current->gateway_refund_reference : null;
        $existingEntry = $this->ledger->entryFor($current->gateway, $reference);
        $isDifferentEntry = $reference !== null && (
            ($storedReference !== null && $reference !== $storedReference)
            || ($existingEntry !== null && !$existingEntry->isOriginal()
                && (int) $existingEntry->refund_id === (int) $current->id)
        );
        $noteRefundId = null;
        if (isset($gateway['raw']['merchant_note'])
            && is_string($gateway['raw']['merchant_note'])
            && preg_match('/Refund #(\d+)/', $gateway['raw']['merchant_note'], $m)) {
            $noteRefundId = (int) $m[1];
        }
        $amountKobo = $gateway['amount_kobo']
            ?? ($isDifferentEntry ? 0 : PaymentService::kobo($current->amount));

        if ($amountKobo < 0) {
            // Negative correction/duplicate figure: rejected as
            // money movement (entry and totals untouched), flagged
            // with a dismiss exit so it is never silently dropped
            // or accepted into accounting.
            $this->flagRefundReconciliation(
                $current,
                $isDifferentEntry
                    ? 'duplicate_gateway_refund' : 'refund_amount_correction',
                ($reference ?? ('refund-' . $current->id))
                    . ':negative:' . $amountKobo,
                $amountKobo,
                [
                    'gateway_status' => $gateway['outcome'] === 'processed'
                        ? 'processed' : 'pending',
                    'gateway_refund_id' => $reference,
                    'invalid_negative_amount' => true,
                    'accounted_amount' => PaymentService::naira(
                        PaymentService::kobo($current->amount)
                    ),
                ],
                $actorId,
            );
            $this->audit('refund.negative_gateway_amount_rejected', $current, $actorId, [
                'rejected_amount' => PaymentService::naira($amountKobo),
            ]);

            return [
                'refund' => $current,
                'gateway_error' => 'Gateway reported a negative refund amount of NGN '
                    . PaymentService::naira($amountKobo)
                    . '; it was rejected and flagged for review.',
            ];
        }

        $recorded = $this->ledger->recordSignal([
            'refund' => $current,
            'payment' => $current->payment()->first(),
            'gateway' => $current->gateway,
            'entry_id' => $reference,
            'note_refund_id' => $noteRefundId,
            'outcome' => $gateway['outcome'],
            'amount_kobo' => $amountKobo,
            'source' => $source,
            'kind' => $isDifferentEntry
                ? GatewayRefundEntry::KIND_DUPLICATE
                : ($claimToken !== null
                    ? GatewayRefundEntry::KIND_ORIGINAL : null),
            'raw' => $gateway['raw'],
        ]);
        $entry = $recorded['entry'];
        $gateway['amount_kobo'] = $amountKobo;
        $current = $current->fresh() ?? $current;

        if (!empty($recorded['conflict'])) {
            if ($this->conflictDismissedIdentical(
                $current->gateway,
                (string) $reference . ':conflict:' . $current->id,
                'duplicate_gateway_refund', $amountKobo, $entry->status,
            )) {
                return ['refund' => $current, 'gateway_error' => null];
            }
            $this->flagRefundReconciliation(
                $current,
                'duplicate_gateway_refund',
                (string) $reference . ':conflict:' . $current->id,
                $amountKobo,
                [
                    'gateway_status' => $entry->status,
                    'gateway_refund_id' => $reference,
                    'conflicting_refund_id' => $entry->refund_id,
                ],
                $actorId,
                reopenResolved: true,
            );
            $this->audit('refund.gateway_entry_conflict', $current, $actorId);

            return [
                'refund' => $current,
                'gateway_error' => 'Gateway refund entry ' . $reference
                    . ' is already recorded against another refund; it has been flagged for review.',
            ];
        }

        // A POST response from a superseded issuance claim (a newer
        // claim is live): its entry is real gateway money and stays
        // in the ledger as a duplicate, but it must not settle or
        // park the refund out from under the live claim.
        if ($claimToken !== null && $current->claim_token !== null
            && $current->claim_token !== $claimToken) {
            if ($entry->isOriginal()
                && $reference !== null && $reference !== $storedReference) {
                $entry->update(['kind' => GatewayRefundEntry::KIND_DUPLICATE]);
                $entry->refresh();
            }
            if (!$entry->isOriginal()
                && $gateway['outcome'] !== 'failed') {
                $this->flagRefundReconciliation(
                    $current,
                    'duplicate_gateway_refund',
                    (string) $reference,
                    $entry->reservedKobo(),
                    [
                        'gateway_status' => $entry->status,
                        'gateway_refund_id' => $reference,
                        'accounted_amount' => PaymentService::naira(
                            $this->ledger->totals($current)['accounted']
                        ),
                    ],
                    $actorId,
                    reopenResolved: $recorded['superseded_resolution']
                        || $recorded['landed'] || $recorded['amount_changed']
                        || ($recorded['status_changed'] ?? false),
                );
                $this->ledger->syncRefund($current);
            }

            return [
                'refund' => $current->fresh() ?? $current,
                'gateway_error' => 'A superseded gateway refund attempt was recorded and flagged for review.',
            ];
        }

        if ($current->status === Refund::STATUS_PROCESSED) {
            return $this->applySignalAfterProcessed(
                $current, $gateway, $actorId, $source, $recorded,
            );
        }

        // Dismissal provenance vs pending signals: an identical
        // pending replay of a refund marked failed with proof (or
        // definitively refused) must never resurrect it to
        // processing, clear provenance, reserve cap, or pass
        // unflagged. Only a genuine amount/status change flags and
        // reserves (via the entry + flagged record, refund stays
        // failed with provenance intact and a dismiss exit; a
        // later processed landing parks via processed-after-failed).
        if ($current->status === Refund::STATUS_FAILED
            && $gateway['outcome'] === 'processing'
            && in_array($current->resolution, [
                'marked_failed_with_proof', 'gateway_refused',
            ], true)) {
            $identicalReplay = !$recorded['created']
                && !$recorded['superseded_resolution']
                && $recorded['previous_amount_kobo'] !== null
                && $amountKobo === $recorded['previous_amount_kobo']
                && ($recorded['previous_status'] === GatewayRefundEntry::STATUS_PENDING
                    || !empty($recorded['contradicted_processed']));
            if ($identicalReplay) {
                $this->audit('refund.dismissal_replay_ignored', $current, $actorId);

                return ['refund' => $current, 'gateway_error' => null];
            }
            $this->flagRefundReconciliation(
                $current,
                $entry->isOriginal()
                    ? 'processed_after_failed' : 'duplicate_gateway_refund',
                (string) ($entry->gateway_entry_id
                    ?? ('refund-' . $current->id)),
                $entry->status === GatewayRefundEntry::STATUS_PENDING
                    ? $entry->maxPendingKobo() : $amountKobo,
                [
                    'gateway_status' => 'pending',
                    'gateway_refund_id' => $entry->gateway_entry_id,
                    'previous_resolution' => $current->resolution,
                    'signal_amount' => PaymentService::naira($amountKobo),
                    'accounted_amount' => PaymentService::naira(
                        $this->ledger->totals($current)['accounted']
                    ),
                ],
                $actorId,
                reopenResolved: true,
            );
            $this->ledger->syncRefund($current);
            $this->audit('refund.pending_after_dismissal_flagged', $current, $actorId, [
                'previous_resolution' => $current->resolution,
            ]);

            return [
                'refund' => $current->fresh() ?? $current,
                'gateway_error' => 'Gateway reports a pending refund after this refund was marked failed with proof; it has been flagged for review.',
            ];
        }

        // Pending revival of a gateway-reported failure (no proof
        // provenance): the entry failed -> pending is a genuine
        // status change, so flag it while applyProcessing revives
        // the refund to processing/reserved. An unchanged pending
        // signal on an already-pending entry of a failed refund is
        // likewise flagged, never silently unflagged.
        if ($current->status === Refund::STATUS_FAILED
            && $gateway['outcome'] === 'processing'
            && $current->resolution === null
            && $entry->isOriginal()) {
            $this->flagRefundReconciliation(
                $current,
                'processed_after_failed',
                (string) ($entry->gateway_entry_id
                    ?? ('refund-' . $current->id)),
                $entry->maxPendingKobo(),
                [
                    'gateway_status' => 'pending',
                    'gateway_refund_id' => $entry->gateway_entry_id,
                    'accounted_amount' => '0.00',
                ],
                $actorId,
                reopenResolved: $recorded['superseded_resolution']
                    || ($recorded['status_changed'] ?? false)
                    || $recorded['created'],
            );
        }

        // Processed signal superseding a failed refund: money has
        // left despite the failed state, whose cap may already have
        // been re-claimed. Park at the ledger processed total with a
        // flagged record — never settle blind, never stuck in failed.
        if ($current->status === Refund::STATUS_FAILED
            && $gateway['outcome'] === 'processed') {
            $parked = DB::transaction(function () use ($current, $gateway, $actorId, $entry, $recorded) {
                $locked = Refund::whereKey($current->id)->lockForUpdate()->first() ?? $current;
                if ($locked->status !== Refund::STATUS_FAILED) {
                    return $locked->fresh();
                }
                $previousResolution = $locked->resolution;
                $totalKobo = $this->ledger->totals($locked)['processed'];
                $locked->update([
                    'status' => Refund::STATUS_PROCESSING,
                    'claim_token' => null,
                    'claim_claimed_at' => null,
                    'gateway_processed_confirmed_at' => now(),
                    'resolution' => null,
                    'gateway_refund_reference' => $entry->isOriginal()
                        ? ($gateway['reference'] ?? $locked->gateway_refund_reference)
                        : $locked->gateway_refund_reference,
                    'gateway_response' => $gateway['raw'],
                    'failure_reason' => 'Gateway reported this refund as processed for NGN '
                        . PaymentService::naira($totalKobo)
                        . ' after it had been marked failed'
                        . ($previousResolution ? ' (' . $previousResolution . ')' : '')
                        . '. Accounting was not applied; accept the gateway amount or '
                        . 'mark failed again with proof that no money left.',
                ]);
                $this->ledger->syncRefund($locked);
                $this->flagRefundReconciliation(
                    $locked,
                    'processed_after_failed',
                    (string) ($gateway['reference']
                        ?? $locked->gateway_refund_reference
                        ?? ('refund-' . $locked->id)),
                    $totalKobo,
                    [
                        'gateway_status' => 'processed',
                        'gateway_refund_id' => $gateway['reference'],
                        'previous_resolution' => $previousResolution,
                        'accounted_amount' => '0.00',
                        'gateway_total' => PaymentService::naira($totalKobo),
                    ],
                    $actorId,
                    reopenResolved: true,
                );
                $this->audit('refund.processed_after_failed', $locked, $actorId, [
                    'previous_resolution' => $previousResolution,
                    'gateway_amount' => PaymentService::naira($totalKobo),
                ]);

                return $locked->fresh();
            });

            return ['refund' => $parked, 'gateway_error' => $parked->failure_reason];
        }

        // Pending signal for a requested/rejected refund: money may
        // leave without our approval. The entry is in the ledger and
        // flagged unclaimed (blocking further refunds); a processed
        // signal parks via the amount guard below.
        if ($gateway['outcome'] === 'processing'
            && in_array($current->status, [Refund::STATUS_REQUESTED, Refund::STATUS_REJECTED], true)
            && $reference !== null) {
            $this->flagRefundReconciliation(
                $current,
                'unclaimed_gateway_refund',
                $reference,
                $entry->maxPendingKobo(),
                [
                    'gateway_status' => 'pending',
                    'gateway_refund_id' => $reference,
                    'local_refund_status' => $current->status,
                ],
                $actorId,
                reopenResolved: $recorded['superseded_resolution'],
            );
            PaymentReconciliation::where('gateway', $current->gateway)
                ->where('gateway_reference', $reference)
                ->where('reason', 'unclaimed_gateway_refund')
                ->where('status', 'flagged')
                ->update(['refund_id' => null]);
            $this->ledger->syncRefund($current);
            $this->audit('refund.pending_signal_unapproved', $current, $actorId);

            return [
                'refund' => $current->fresh() ?? $current,
                'gateway_error' => 'Gateway reports a pending refund for a refund that was not approved; it has been flagged for review.',
            ];
        }

        // Failed duplicate entry: close its record, release its
        // reservation, never flip the original refund to failed. A
        // failed signal contradicted by a processed entry keeps the
        // duplicate flagged (money left).
        if ($gateway['outcome'] === 'failed' && !$entry->isOriginal()) {
            if ($entry->status === GatewayRefundEntry::STATUS_PROCESSED) {
                if ($entry->isDismissed()) {
                    return ['refund' => $current, 'gateway_error' => null];
                }
                $this->flagRefundReconciliation(
                    $current,
                    'duplicate_gateway_refund',
                    (string) $reference,
                    $entry->amountKobo(),
                    [
                        'gateway_status' => 'processed',
                        'gateway_refund_id' => $reference,
                        'accounted_amount' => PaymentService::naira(
                            $this->ledger->totals($current)['accounted']
                        ),
                    ],
                    $actorId,
                    reopenResolved: true,
                );
                $this->ledger->syncRefund($current);

                return [
                    'refund' => $current->fresh() ?? $current,
                    'gateway_error' => $current->failure_reason
                        ?? 'A duplicate gateway refund for this refund has been flagged for review.',
                ];
            }
            PaymentReconciliation::where('gateway', $current->gateway)
                ->where('gateway_reference', (string) $reference)
                ->where('reason', 'duplicate_gateway_refund')
                ->where('status', 'flagged')
                ->update([
                    'status' => 'resolved_dismissed',
                    'resolved_at' => now(),
                    'resolution_reason' => 'Duplicate gateway entry reported failed; no money left for it.',
                ]);
            $this->ledger->syncRefund($current);
            $this->audit('refund.duplicate_entry_failed', $current, $actorId);
            $fresh = $current->fresh() ?? $current;

            return [
                'refund' => $fresh,
                'gateway_error' => $fresh->isParkedMismatch()
                    ? $fresh->failure_reason : null,
            ];
        }

        $totals = $this->ledger->totals($current);
        $isParked = $wasParked;

        // Duplicate processed entry while the original is still
        // in-flight: exposure is the ledger reservation (requested /
        // pending-max original + duplicate), flagged, unconfirmed.
        // Amount changes and dismissed landings update the same
        // entry and re-flag — never discarded as a replay.
        if ($gateway['outcome'] === 'processed' && !$entry->isOriginal()
            && !$isParked
            && in_array($current->status, [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING], true)) {
            if ($entry->resolution !== null
                && !$recorded['superseded_resolution']
                && !$recorded['landed'] && !$recorded['amount_changed']) {
                return ['refund' => $current, 'gateway_error' => null];
            }
            $updated = DB::transaction(function () use ($current, $gateway, $actorId, $entry, $recorded) {
                $locked = Refund::whereKey($current->id)->lockForUpdate()->first() ?? $current;
                $exposureKobo = $this->ledger->refundReservedKobo($locked);
                $locked->update([
                    'status' => Refund::STATUS_PROCESSING,
                    'resolution' => null,
                    'gateway_processed_confirmed_at' => null,
                    'failure_reason' => 'A duplicate gateway refund of NGN '
                        . PaymentService::naira($entry->amountKobo())
                        . ' processed for this refund; total gateway exposure is NGN '
                        . PaymentService::naira($exposureKobo)
                        . '. Refresh until the original entry confirms, then resolve the mismatch.',
                ]);
                $this->ledger->syncRefund($locked);
                $this->flagRefundReconciliation(
                    $locked,
                    'duplicate_gateway_refund',
                    (string) $entry->gateway_entry_id,
                    $entry->amountKobo(),
                    [
                        'gateway_status' => 'processed',
                        'gateway_refund_id' => $entry->gateway_entry_id,
                        'gateway_total' => PaymentService::naira($exposureKobo),
                        'accounted_amount' => PaymentService::naira(
                            $this->ledger->totals($locked)['accounted']
                        ),
                    ],
                    $actorId,
                    reopenResolved: $recorded['superseded_resolution']
                        || $recorded['landed'] || $recorded['amount_changed']
                        || ($recorded['status_changed'] ?? false),
                );
                $this->audit('refund.duplicate_gateway_refund', $locked, $actorId);

                return $locked->fresh();
            });

            return ['refund' => $updated, 'gateway_error' => $updated->failure_reason];
        }

        // Parked mismatch: money has left at the ledger processed
        // total. Pending/failed signals on the original never mutate
        // it; processed corrections/duplicates update only their
        // entry and re-park at the new sum; a pending duplicate is
        // flagged and reserved without entering the accept-able
        // total. Only resolveMismatch() settles it.
        if ($isParked) {
            if ($gateway['outcome'] === 'processed') {
                $totalKobo = $totals['processed'];
                $changed = $recorded['created'] || $recorded['landed']
                    || $recorded['amount_changed']
                    || $recorded['superseded_resolution'];
                if ($changed) {
                    $reparked = DB::transaction(function () use (
                        $current, $gateway, $actorId, $entry, $recorded, $totalKobo,
                    ) {
                        $locked = Refund::whereKey($current->id)->lockForUpdate()->first() ?? $current;
                        $previousKobo = $locked->gateway_amount === null
                            ? PaymentService::kobo($locked->amount)
                            : PaymentService::kobo($locked->gateway_amount);
                        $locked->update([
                            'status' => Refund::STATUS_PROCESSING,
                            'claim_token' => null,
                            'claim_claimed_at' => null,
                            'gateway_processed_confirmed_at' => now(),
                            'resolution' => null,
                            'gateway_refund_reference' => $entry->isOriginal()
                                ? ($gateway['reference'] ?? $locked->gateway_refund_reference)
                                : $locked->gateway_refund_reference,
                            'gateway_response' => $gateway['raw'],
                            'failure_reason' => 'Gateway corrected the processed refunded amount to NGN '
                                . PaymentService::naira($totalKobo)
                                . ' (previously reported NGN ' . PaymentService::naira($previousKobo)
                                . '), which does not match this refund of NGN '
                                . PaymentService::naira(PaymentService::kobo($locked->amount))
                                . '. Accounting was not applied; review manually.',
                        ]);
                        $this->ledger->syncRefund($locked);
                        $isDuplicate = !$entry->isOriginal();
                        $this->flagRefundReconciliation(
                            $locked,
                            $isDuplicate
                                ? 'duplicate_gateway_refund'
                                : 'refund_amount_correction',
                            $isDuplicate
                                ? (string) $entry->gateway_entry_id
                                : (($entry->gateway_entry_id ?? ('refund-' . $locked->id))
                                    . ':correction:' . $previousKobo . '->' . $totalKobo),
                            $isDuplicate
                                ? $entry->amountKobo()
                                : $totalKobo - $previousKobo,
                            [
                                'gateway_status' => 'processed',
                                'gateway_refund_id' => $entry->gateway_entry_id,
                                'accounted_amount' => '0.00',
                                'gateway_total' => PaymentService::naira($totalKobo),
                            ],
                            $actorId,
                            reopenResolved: $recorded['superseded_resolution']
                                || $recorded['landed'] || $recorded['amount_changed'],
                        );
                        $this->audit('refund.mismatch_corrected', $locked, $actorId, [
                            'previous_gateway_amount' => PaymentService::naira($previousKobo),
                            'corrected_gateway_amount' => PaymentService::naira($totalKobo),
                        ]);

                        return $locked->fresh();
                    });

                    return ['refund' => $reparked, 'gateway_error' => $reparked->failure_reason];
                }

                return [
                    'refund' => $current,
                    'gateway_error' => $current->failure_reason
                        ?? 'This refund has an unresolved gateway amount mismatch.',
                ];
            }

            if ($gateway['outcome'] === 'processing' && !$entry->isOriginal()) {
                if ($entry->resolution !== 'dismissed'
                    || $recorded['superseded_resolution']) {
                    $this->flagRefundReconciliation(
                        $current,
                        'duplicate_gateway_refund',
                        (string) $reference,
                        $entry->maxPendingKobo(),
                        [
                            'gateway_status' => 'pending',
                            'gateway_refund_id' => $reference,
                            'gateway_total' => PaymentService::naira($totals['processed']),
                            'accounted_amount' => '0.00',
                        ],
                        $actorId,
                        reopenResolved: $recorded['superseded_resolution'],
                    );
                }
                $this->ledger->syncRefund($current);
            }

            $this->audit('refund.parked_signal_ignored', $current, $actorId, [
                'ignored_outcome' => $gateway['outcome'],
                'ignored_amount' => PaymentService::naira($amountKobo),
            ]);

            return [
                'refund' => $current->fresh() ?? $current,
                'gateway_error' => $current->failure_reason
                    ?? 'This refund has an unresolved gateway amount mismatch.',
            ];
        }

        // Amount guard: a processed total that differs from the
        // requested amount, a processed total with a still-pending
        // duplicate on top, or money left for a requested/rejected
        // refund parks at the ledger processed total — always with a
        // flagged reconciliation record, so accept has a
        // flagged-truth exit even if the cap has since moved.
        if ($gateway['outcome'] === 'processed') {
            $totalKobo = $totals['processed'];
            $discrepancy = $totalKobo !== PaymentService::kobo($current->amount)
                || $totals['has_pending_duplicate']
                || !$entry->isOriginal()
                || in_array($current->status, [Refund::STATUS_REQUESTED, Refund::STATUS_REJECTED], true);
            if ($discrepancy) {
                $parked = DB::transaction(function () use (
                    $current, $gateway, $actorId, $claimToken, $entry, $recorded, $totalKobo,
                ) {
                    $locked = Refund::whereKey($current->id)->lockForUpdate()->first() ?? $current;
                    $supersededByNewClaim = $claimToken !== null
                        && $locked->claim_token !== null
                        && $locked->claim_token !== $claimToken;
                    if ($locked->status === Refund::STATUS_PROCESSED
                        || $supersededByNewClaim) {
                        return $locked->fresh();
                    }
                    $locked->update([
                        'status' => Refund::STATUS_PROCESSING,
                        'claim_token' => null,
                        'claim_claimed_at' => null,
                        'gateway_processed_confirmed_at' => now(),
                        'resolution' => null,
                        'gateway_refund_reference' => $entry->isOriginal()
                            ? ($claimToken !== null && $gateway['reference']
                                ? $gateway['reference']
                                : ($locked->gateway_refund_reference ?? $gateway['reference']))
                            : $locked->gateway_refund_reference,
                        'gateway_response' => $gateway['raw'],
                        'failure_reason' => 'Gateway reported a processed refunded amount of NGN '
                            . PaymentService::naira($totalKobo)
                            . ' which does not match this refund of NGN '
                            . PaymentService::naira(PaymentService::kobo($locked->amount))
                            . '. Accounting was not applied; review manually.',
                    ]);
                    $this->ledger->syncRefund($locked);

                    // Plain park always flags. An existing unclaimed
                    // record for this entry is linked instead of
                    // duplicated, so accepting closes it.
                    $unclaimed = $entry->gateway_entry_id;
                    $linkedUnclaimed = $unclaimed !== null
                        ? PaymentReconciliation::where('gateway', $locked->gateway)
                            ->where('gateway_reference', (string) $unclaimed)
                            ->where('reason', 'unclaimed_gateway_refund')
                            ->where('status', 'flagged')
                            ->first()
                        : null;
                    if ($linkedUnclaimed) {
                        $linkedUnclaimed->update([
                            'refund_id' => $locked->id,
                            'amount' => PaymentService::naira($entry->status === GatewayRefundEntry::STATUS_PENDING ? $entry->maxPendingKobo() : $entry->amountKobo()),
                            'payload' => array_merge($linkedUnclaimed->payload ?? [], [
                                'gateway_status' => 'processed',
                                'gateway_refund_id' => $entry->gateway_entry_id,
                                'gateway_total' => PaymentService::naira($totalKobo),
                            ]),
                        ]);
                    } else {
                        $isDuplicate = !$entry->isOriginal();
                        $this->flagRefundReconciliation(
                            $locked,
                            $isDuplicate
                                ? 'duplicate_gateway_refund'
                                : 'refund_amount_correction',
                            $isDuplicate
                                ? (string) $entry->gateway_entry_id
                                : (($entry->gateway_entry_id ?? ('refund-' . $locked->id))
                                    . ':correction:'
                                    . PaymentService::kobo($locked->amount)
                                    . '->' . $totalKobo),
                            $isDuplicate
                                ? $entry->amountKobo()
                                : $totalKobo - PaymentService::kobo($locked->amount),
                            [
                                'gateway_status' => 'processed',
                                'gateway_refund_id' => $entry->gateway_entry_id,
                                'accounted_amount' => '0.00',
                                'gateway_total' => PaymentService::naira($totalKobo),
                            ],
                            $actorId,
                            reopenResolved: $recorded['superseded_resolution']
                                || $recorded['landed'] || $recorded['amount_changed'],
                        );
                    }
                    $this->audit('refund.amount_mismatch', $locked, $actorId);

                    return $locked->fresh();
                });

                return ['refund' => $parked, 'gateway_error' => $parked->failure_reason];
            }
        }

        return match ($gateway['outcome']) {
            'processed' => [
                'refund' => $this->applyProcessed($current, $gateway, $actorId, $source, $claimToken),
                'gateway_error' => null,
            ],
            'failed' => $this->gatewayFailed(
                $current,
                'The gateway reported this refund as failed.',
                $actorId,
                $claimToken,
                definitive: false,
            ),
            default => [
                'refund' => $this->applyProcessing($current, $gateway, $actorId, $source, $claimToken),
                'gateway_error' => null,
            ],
        };
    }


    /**
     * A claim-token outcome applies only while that claim is still the
     * refund's claim. If a webhook/refresh already settled or adopted
     * the refund (clearing the claim), the POST response is stale and
     * must not overwrite the newer state.
     */
    private function claimSuperseded(Refund $locked, ?string $claimToken): bool
    {
        return $claimToken !== null && $locked->claim_token !== $claimToken;
    }

    private function applyProcessing(Refund $refund, array $gateway, ?int $actorId, string $source, ?string $claimToken = null): Refund
    {
        return DB::transaction(function () use ($refund, $gateway, $actorId, $source, $claimToken) {
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;

            // Terminal states and not-yet-approved requests never move
            // on a processing signal. A parked mismatch is never
            // mutated by a pending signal (handled in
            // applyGatewayOutcome; this is defence in depth).
            if ($locked->isTerminal() || $locked->status === Refund::STATUS_REQUESTED
                || $locked->isParkedMismatch()) {
                return $locked;
            }
            // Defence in depth: a pending signal never resurrects a
            // proof-marked/definitively-refused failed refund
            // (applyGatewayOutcome flags genuine changes instead).
            if ($locked->status === Refund::STATUS_FAILED
                && in_array($locked->resolution, [
                    'marked_failed_with_proof', 'gateway_refused',
                ], true)) {
                return $locked;
            }
            if ($this->claimSuperseded($locked, $claimToken)) {
                return $locked;
            }

            // The pending signal is already in the ledger: the
            // original entry's max_pending_amount is the maximum
            // pending figure seen (a later pending signal can raise
            // the reservation, never lower it), and a pending
            // duplicate entry reserves and flags on top. Pending
            // never parks and can never be accepted/settled; only a
            // processed signal parks or corrects the amount.
            $entry = $this->ledger->entryFor($locked->gateway, $gateway['reference']);
            if ($entry && !$entry->isOriginal()
                && $entry->resolution !== 'dismissed') {
                $this->flagRefundReconciliation(
                    $locked,
                    'duplicate_gateway_refund',
                    (string) $gateway['reference'],
                    $entry->maxPendingKobo(),
                    [
                        'gateway_status' => 'pending',
                        'gateway_refund_id' => $gateway['reference'],
                        'included_amount' => PaymentService::naira($entry->maxPendingKobo()),
                        'accounted_amount' => PaymentService::naira(
                            $this->ledger->totals($locked)['accounted']
                        ),
                    ],
                    $actorId,
                    reopenResolved: true,
                );
            }

            $locked->update([
                'status' => Refund::STATUS_PROCESSING,
                // Gateway accepted/adopted: issuance claim released.
                // A pending signal supersedes any earlier failure
                // provenance; it is not processed confirmation.
                'claim_token' => null,
                'claim_claimed_at' => null,
                'resolution' => null,
                'gateway_processed_confirmed_at' => null,
                // New issuance (claim path) replaces the reference;
                // webhook/refresh keep the first known reference.
                // A pending duplicate never becomes the stored
                // original reference.
                'gateway_refund_reference' => $claimToken !== null && $gateway['reference']
                    ? $gateway['reference']
                    : ($locked->gateway_refund_reference
                        ?? ($entry && $entry->isOriginal()
                            ? $gateway['reference'] : null)),
                'gateway_response' => $gateway['raw'],
            ]);
            $this->ledger->syncRefund($locked);
            $locked->refresh();
            $pendingMismatch = $locked->gateway_amount !== null
                && PaymentService::kobo($locked->gateway_amount)
                    !== PaymentService::kobo($locked->amount);
            $locked->update([
                'failure_reason' => $pendingMismatch
                    ? 'Gateway reports a pending refund amount of NGN '
                        . PaymentService::naira(PaymentService::kobo($locked->gateway_amount))
                        . ' which does not match this refund of NGN '
                        . PaymentService::naira(PaymentService::kobo($locked->amount))
                        . '. It is not confirmed processed, so accounting was not applied; '
                        . 'refresh the status until the gateway confirms the outcome.'
                    : null,
            ]);
            $this->audit('refund.' . $source . '_processing', $locked, $actorId, $gateway['amount_kobo'] !== null ? [
                'pending_gateway_amount' => PaymentService::naira($gateway['amount_kobo']),
                'recorded_gateway_amount' => $locked->gateway_amount === null
                    ? null
                    : PaymentService::naira(PaymentService::kobo($locked->gateway_amount)),
            ] : []);

            return $locked->fresh();
        });
    }

    /**
     * The exactly-once accounting transition. Duplicate processed
     * signals (webhook + refresh + retry) serialize on the refund row
     * lock and all but the first see `processed` and no-op.
     *
     * Credited-portion accounting: refunds consume the payment's
     * excess (amount - credited_amount) first. Only the part of this
     * refund beyond the excess — given every previously processed
     * refund, in chronological allocation — decrements
     * invoice.paid_amount. The portion is stored on the refund row
     * (credited_amount) so partial refunds never double-decrement.
     */
    private function applyProcessed(Refund $refund, array $gateway, ?int $actorId, string $source, ?string $claimToken = null): Refund
    {
        return DB::transaction(function () use ($refund, $gateway, $actorId, $source, $claimToken) {
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;

            if ($locked->status === Refund::STATUS_PROCESSED) {
                return $locked;
            }
            if ($this->claimSuperseded($locked, $claimToken)) {
                return $locked;
            }
            // A racing mark_failed/correction-dismissal provenance
            // must never be settled over by a stale accept/manual
            // applyProcessed: processed-after-failed re-parks via
            // applyGatewayOutcome instead.
            if (in_array($locked->resolution, [
                'marked_failed_with_proof', 'correction_dismissed_with_proof',
            ], true) && $source === 'mismatch_resolution') {
                return $locked;
            }

            // Only an approved/in-flight refund can settle. A requested
            // or rejected refund reaching here is an anomaly (gateway
            // refund we never sent): audit and leave state untouched.
            if (!in_array($locked->status, [
                Refund::STATUS_APPROVED,
                Refund::STATUS_PROCESSING,
                Refund::STATUS_FAILED,
            ], true)) {
                $this->audit('refund.processed_anomaly', $locked, $actorId);

                return $locked;
            }

            $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
            $amountKobo = PaymentService::kobo($locked->amount);

            // Excess-first allocation against previously processed
            // refunds (chronological; stored credited_amount on those
            // rows records the same allocation).
            $creditedPortionKobo = $amountKobo;
            if ($payment) {
                $priorRefundedKobo = (int) Refund::where('payment_id', $payment->id)
                    ->where('status', Refund::STATUS_PROCESSED)
                    ->whereKeyNot($locked->id)
                    ->pluck('amount')
                    ->sum(fn ($amount) => PaymentService::kobo($amount));
                $excessKobo = $payment->excessKobo();
                $priorCreditedKobo = max(0, min(
                    $payment->creditedKobo(),
                    $priorRefundedKobo - $excessKobo,
                ));
                $creditedPortionKobo = max(0, min(
                    $amountKobo,
                    $priorRefundedKobo + $amountKobo - $excessKobo,
                    $payment->creditedKobo() - $priorCreditedKobo,
                ));
            }

            // CAS settle transition: exactly one caller moves the
            // refund into processed (and decrements the invoice);
            // a stale/parallel settler sees 0 rows and no-ops.
            $cas = Refund::whereKey($locked->id)
                ->where('status', $locked->status)
                ->where('amount', $locked->amount)
                ->when($claimToken !== null,
                    fn ($q) => $q->where('claim_token', $claimToken))
                ->update([
                    'status' => Refund::STATUS_PROCESSED,
                    'processed_at' => now(),
                    'failure_reason' => $locked->resolution === null
                        && str_contains((string) $locked->failure_reason, 'remains unaccounted')
                        ? $locked->failure_reason : null,
                    'claim_token' => null,
                    'claim_claimed_at' => null,
                    'gateway_processed_confirmed_at' => now(),
                    'credited_amount' => PaymentService::naira($creditedPortionKobo),
                    'gateway_refund_reference' => $claimToken !== null && $gateway['reference']
                        ? $gateway['reference']
                        : ($locked->gateway_refund_reference ?? $gateway['reference']),
                    'gateway_response' => $gateway['raw'],
                    'updated_at' => now(),
                ]);
            if ($cas !== 1) {
                return $locked->fresh() ?? $locked;
            }
            $locked->refresh();
            // Ledger accounting: the settled amount is allocated
            // across processed entries (original first), and the
            // derived gateway_amount syncs from the entries — an
            // unconfirmed pending figure clears, an accepted total
            // stays as the audit record, a still-pending duplicate
            // stays out of the processed total.
            $this->ledger->ensureOriginalEntry($locked);
            $this->ledger->allocateAccounted($locked, $amountKobo);
            $this->ledger->syncRefund($locked);
            $locked->refresh();

            if ($payment) {
                // refunded_amount is the accounted total of processed
                // refunds — gateway truth, never capped at the payment
                // amount (an accepted correction/duplicate can take
                // it past the payment amount, flagged as such).
                $refundedKobo = (int) Refund::where('payment_id', $payment->id)
                    ->where('status', Refund::STATUS_PROCESSED)
                    ->pluck('amount')
                    ->sum(fn ($amount) => PaymentService::kobo($amount));
                $payment->update(['refunded_amount' => PaymentService::naira($refundedKobo)]);

                // Only the credited portion reopens the invoice. A
                // refund of pure excess leaves a paid invoice paid.
                if ($locked->invoice_id && $creditedPortionKobo > 0) {
                    $invoice = Invoice::whereKey($locked->invoice_id)->lockForUpdate()->first();
                    if ($invoice) {
                        $paidKobo = max(0, PaymentService::kobo($invoice->paid_amount ?? 0) - $creditedPortionKobo);
                        $invoiceKobo = PaymentService::kobo($invoice->amount);
                        $fullyPaid = $paidKobo >= $invoiceKobo && $invoiceKobo > 0;

                        $invoice->update([
                            'paid_amount' => PaymentService::naira($paidKobo),
                            'status' => $fullyPaid ? 'paid' : ($paidKobo > 0 ? 'partial' : 'pending'),
                            'paid_at' => $fullyPaid ? $invoice->paid_at : null,
                        ]);
                    }
                }

                // Full refund of the payment voids its receipt; a partial
                // refund leaves it valid with a presenter note.
                if (PaymentService::kobo($payment->amount) > 0
                    && $refundedKobo >= PaymentService::kobo($payment->amount)) {
                    $receipt = Receipt::where('payment_id', $payment->id)->lockForUpdate()->first();
                    if ($receipt && !$receipt->isVoided()) {
                        $receipt->update([
                            'voided_at' => now(),
                            'void_reason' => 'Payment fully refunded (refund #' . $locked->id . ').',
                        ]);
                    }
                }
            }

            $this->closeAccountedUnclaimedRecords($locked);
            if ($payment) {
                $this->flagExcessReceivable(
                    $payment, $locked,
                    (int) Refund::where('payment_id', $payment->id)
                        ->where('status', Refund::STATUS_PROCESSED)
                        ->pluck('amount')
                        ->sum(fn ($amount) => PaymentService::kobo($amount)),
                    $actorId,
                );
            }
            $this->audit('refund.' . $source . '_processed', $locked, $actorId);

            return $locked->fresh();
        });
    }

    private function applyFailed(Refund $refund, string $reason, ?int $actorId, string $source, ?string $claimToken = null, bool $definitive = false): Refund
    {
        return DB::transaction(function () use ($refund, $reason, $actorId, $source, $claimToken, $definitive) {
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;

            if ($this->claimSuperseded($locked, $claimToken)) {
                return $locked;
            }

            // Already failed with recorded provenance (admin-marked
            // with proof, or a definitive refusal): a confirming
            // failed signal must not erase that provenance or the
            // stored gateway amount.
            if ($locked->status === Refund::STATUS_FAILED
                && in_array($locked->resolution, ['marked_failed_with_proof', 'gateway_refused'], true)) {
                $this->audit('refund.failed_confirmed', $locked, $actorId);

                return $locked;
            }

            // Parked mismatch: money may have left at the gateway
            // amount. A late failed signal must not flip it to failed
            // or release its reserved cap.
            if ($locked->isParkedMismatch()) {
                $this->audit('refund.failed_ignored_parked_mismatch', $locked, $actorId);

                return $locked;
            }

            // Processed is terminal: a late failure signal cannot claw
            // back settled accounting. Already-failed is idempotent.
            if ($locked->status === Refund::STATUS_PROCESSED
                || $locked->status === Refund::STATUS_REJECTED
                || $locked->status === Refund::STATUS_REQUESTED) {
                if ($locked->status === Refund::STATUS_PROCESSED) {
                    $this->audit('refund.failed_after_processed', $locked, $actorId);
                }

                return $locked;
            }

            if ($definitive
                && $this->ledger->entriesFor($locked)->isEmpty()) {
                // Definitive refusal / never-sent attempt: record the
                // failed attempt in the ledger (no gateway entry id
                // exists) so every signal path writes through it.
                $this->ledger->recordSignal([
                    'refund' => $locked,
                    'payment' => $locked->payment()->first(),
                    'gateway' => $locked->gateway,
                    'entry_id' => null,
                    'note_refund_id' => $locked->id,
                    'outcome' => 'failed',
                    'amount_kobo' => PaymentService::kobo($locked->amount),
                    'source' => $source,
                    'kind' => GatewayRefundEntry::KIND_ORIGINAL,
                    'raw' => ['definitive_refusal' => $reason],
                ]);
            }
            $locked->update([
                'status' => Refund::STATUS_FAILED,
                'failure_reason' => $reason,
                'claim_token' => null,
                'claim_claimed_at' => null,
                // Failure provenance: a definitive refusal/never-sent
                // attempt may retry without proof-of-absence; a
                // gateway-reported failure may not (resolution null).
                'resolution' => $definitive ? 'gateway_refused' : null,
                // An unconfirmed pending mismatch that failed moved
                // no money: clear its figure so the cap is fully
                // released and a retry starts clean. (Parked
                // mismatches never reach here.) The ledger sync
                // below re-derives the figure from entries (a
                // still-pending duplicate keeps reserving).
                'gateway_amount' => $locked->hasProcessedConfirmation()
                    ? $locked->gateway_amount
                    : null,
                'gateway_processed_confirmed_at' => $locked->hasProcessedConfirmation()
                    ? $locked->gateway_processed_confirmed_at
                    : null,
            ]);
            $this->ledger->syncRefund($locked);
            $this->audit('refund.' . $source . '_failed', $locked, $actorId);

            return $locked->fresh();
        });
    }

    /**
     * Admin resolution of a parked amount mismatch (gateway PROCESSED
     * a different amount than requested; refund sits in `processing`
     * with gateway_amount + processed confirmation stored and its cap
     * reserved at the gateway amount), a post-settlement correction
     * (settled refund, gateway total changed / duplicate entry), plus
     * the manual exits for a gateway-accepted refund with no stored
     * gateway refund id (nothing addressable to poll — e.g. a
     * Flutterwave acceptance without an id — which would otherwise
     * reserve its cap forever). Every state has an exit; no action
     * runs during a live issuance claim (a gateway POST may be in
     * flight — wait for it to settle or go stale).
     *
     *  - accept_gateway_amount: accounting adjusts to the amount that
     *    actually left (refund amount becomes gateway_amount). For a
     *    parked refund the exactly-once processed transition applies
     *    accounting; for a post-settlement correction only the delta
     *    adjusts (invoice credited portion, payment refunded total,
     *    receipt void state), so total accounted equals gateway
     *    truth. Requires STORED PROCESSED CONFIRMATION — a pending
     *    mismatch can never be accepted/settled pre-confirmation.
     *    Bounded by the payment/refundable cap unless a flagged
     *    correction/duplicate/processed-after-failed reconciliation
     *    proves the gateway already took more: then accounting
     *    follows the flagged truth instead of stranding it.
     *  - mark_failed: only with explicit proof (proof_confirmed=true
     *    AND a proof_reference) that no money left / no extra money
     *    left; only then is the cap released (or, for a correction,
     *    the correction dismissed and settled accounting kept). If
     *    a processed signal later supersedes it, the refund re-parks
     *    as resolvable — never stuck.
     *  - manual_confirm_processed: no-id in-flight (or failed) refund
     *    only, with proof (proof_confirmed + proof_reference), never
     *    during a live claim. Pinned to the gateway amount where one
     *    is known — a different manual amount is refused; otherwise
     *    settles at $manualAmount if given, else the requested
     *    amount, bounded by the caps, audited with the proof.
     *
     * @throws PaymentException 409 not resolvable / live claim, 422 proof/cap missing
     */
    public function resolveMismatch(
        User $admin,
        Refund $refund,
        string $action,
        bool $proofConfirmed = false,
        ?string $proofReference = null,
        mixed $manualAmount = null,
        ?int $expectedGatewayAmountKobo = null,
    ): Refund {
        if (!in_array($action, ['accept_gateway_amount', 'accept_original_only', 'mark_failed', 'manual_confirm_processed'], true)) {
            throw new PaymentException('Unknown mismatch resolution action.', 422);
        }
        if (in_array($action, ['mark_failed', 'manual_confirm_processed'], true)) {
            $this->assertMakerChecker($admin, $refund, str_replace('_', ' ', $action));
        }
        // Snapshot the state the admin adjudicated: a racing signal
        // that changes amount/gateway total/status/resolution
        // before this unit locks the graph aborts with 409 (the
        // new truth stays flagged) instead of silently settling or
        // dismissing a figure the admin never saw.
        $snapshot = [
            'status' => $refund->status,
            'amount' => PaymentService::kobo($refund->amount),
            'gateway_amount' => $refund->gateway_amount === null
                ? null : PaymentService::kobo($refund->gateway_amount),
            'resolution' => $refund->resolution,
        ];

        // Whole resolution is ONE graph-locked unit, including the
        // exactly-once processed transition and record closure:
        // no window where a parallel duplicate/manual/accept can
        // interleave between amount adjustment and accounting.
        return $this->transact(function () use ($admin, $refund, $action, $proofConfirmed, $proofReference, $manualAmount, $snapshot, $expectedGatewayAmountKobo) {
        [$settled, $needsApplyProcessed] = DB::transaction(function () use ($admin, $refund, $action, $proofConfirmed, $proofReference, $manualAmount, $snapshot, $expectedGatewayAmountKobo) {
            $graph = $this->lockGraphForRefund($refund);
            $locked = $graph['refunds']->get($refund->id)
                ?? Refund::whereKey($refund->id)->lockForUpdate()->first() ?? $refund;
            if ($locked->status !== $snapshot['status']
                || PaymentService::kobo($locked->amount) !== $snapshot['amount']
                || ($locked->gateway_amount === null ? null
                    : PaymentService::kobo($locked->gateway_amount)) !== $snapshot['gateway_amount']
                || $locked->resolution !== $snapshot['resolution']) {
                throw new PaymentException(
                    'This refund changed state while being resolved (a gateway signal may have arrived); review its current gateway total before resolving again.',
                    409,
                );
            }

            // Review guard: the admin adjudicated a specific gateway
            // total (expected_gateway_amount from the screen they
            // reviewed); a correction since then aborts 409 with the
            // new truth still flagged, never silently accepted.
            if ($expectedGatewayAmountKobo !== null
                && in_array($action, [
                    'accept_gateway_amount', 'accept_original_only',
                ], true)
                && ($locked->gateway_amount === null
                    || PaymentService::kobo($locked->gateway_amount)
                        !== $expectedGatewayAmountKobo)) {
                throw new PaymentException(
                    'The gateway total for this refund changed since it was reviewed '
                    . '(now NGN ' . ($locked->gateway_amount === null
                        ? 'not recorded'
                        : PaymentService::naira(
                            PaymentService::kobo($locked->gateway_amount)
                        ))
                    . '); review its current gateway total before accepting again.',
                    409,
                );
            }

            if ($locked->claim_token !== null && !$this->claimIsStale($locked)) {
                throw new PaymentException(
                    'This refund is currently being issued to the gateway. '
                    . 'Wait for that attempt to settle (or its claim to go stale) before resolving it manually.',
                    409,
                );
            }

            $this->ledger->ensureOriginalEntry($locked);
            $ledgerTotals = $this->ledger->totals($locked);
            $isCorrection = $locked->isPostSettlementCorrection();
            $isMismatchCandidate = $locked->resolution === null
                && in_array($locked->status, [
                    Refund::STATUS_PROCESSING,
                    Refund::STATUS_APPROVED,
                    Refund::STATUS_FAILED,
                ], true)
                && (($locked->gateway_amount !== null
                        && ($locked->hasAmountMismatch()
                            || $locked->gateway_processed_confirmed_at !== null))
                    || $ledgerTotals['original_processed']
                    || $locked->isPendingMismatch());
            $isNoIdInFlight = in_array($locked->status, [
                    Refund::STATUS_PROCESSING,
                    Refund::STATUS_APPROVED,
                    Refund::STATUS_FAILED,
                ], true)
                && empty($locked->gateway_refund_reference);
            $hasFlaggedRecord = PaymentReconciliation::where('refund_id', $locked->id)
                ->where('status', 'flagged')
                ->whereIn('reason', self::REFUND_RECONCILIATION_REASONS)
                ->exists();

            if ($action === 'mark_failed') {
                // Accepted/manual-confirmed provenance is terminal
                // for mark_failed: a racing mark_failed must never
                // overwrite an accept/manual settlement in flight
                // between its transaction and applyProcessed().
                if (in_array($locked->resolution, [
                    'accepted_gateway_amount', 'manual_confirmed_processed',
                ], true)) {
                    throw new PaymentException(
                        'This refund has already been accepted/confirmed as processed and cannot be marked failed.',
                        409,
                    );
                }
                $candidate = $isCorrection || $isMismatchCandidate || $isNoIdInFlight
                    || in_array($locked->status, [
                        Refund::STATUS_PROCESSING,
                        Refund::STATUS_APPROVED,
                    ], true);
                if (!$candidate) {
                    throw new PaymentException('This refund has no unresolved amount mismatch.', 409);
                }
                if (!$proofConfirmed || trim((string) $proofReference) === '') {
                    throw new PaymentException(
                        'Marking this refund failed releases its reserved balance. '
                        . 'Confirm with proof from the gateway that no money left the account '
                        . '(proof_confirmed=true and a proof_reference, e.g. the gateway '
                        . 'dashboard reference) before doing this.',
                        422,
                    );
                }

                if ($isCorrection) {
                    // Dismiss the correction: settled accounting at
                    // the original amount stands, on the admin's
                    // proof that no extra money left.
                    $locked->update([
                        'resolution' => 'correction_dismissed_with_proof',
                        'failure_reason' => 'Admin dismissed the gateway correction with proof '
                            . 'that no extra money left the account. Proof: '
                            . mb_substr((string) $proofReference, 0, 255) . '.',
                        'claim_token' => null,
                        'claim_claimed_at' => null,
                    ]);
                    $this->resolveRefundReconciliations(
                        $locked, 'resolved_dismissed', $admin->id,
                        'Correction dismissed with proof: ' . mb_substr((string) $proofReference, 0, 255),
                    );
                    $this->ledger->syncRefund($locked);
                    $this->audit('refund.correction_dismissed', $locked, $admin->id, [
                        'proof_reference' => mb_substr((string) $proofReference, 0, 255),
                    ]);

                    return [$locked->fresh(), false];
                }

                $locked->update([
                    'status' => Refund::STATUS_FAILED,
                    'claim_token' => null,
                    'claim_claimed_at' => null,
                    'resolution' => 'marked_failed_with_proof',
                    'failure_reason' => 'Admin marked failed with gateway proof that no money left '
                        . 'the account'
                        . ($locked->gateway_amount !== null
                            ? ' (gateway had reported NGN '
                                . PaymentService::naira(PaymentService::kobo($locked->gateway_amount)) . ')'
                            : '')
                        . '. Proof: ' . mb_substr((string) $proofReference, 0, 255) . '.',
                ]);
                $this->resolveRefundReconciliations(
                    $locked, 'resolved_dismissed', $admin->id,
                    'Marked failed with proof: ' . mb_substr((string) $proofReference, 0, 255),
                );
                $this->ledger->markEntriesResolved($locked, 'dismissed');
                $this->ledger->syncRefund($locked);
                $this->audit('refund.mismatch_marked_failed', $locked, $admin->id, [
                    'proof_reference' => mb_substr((string) $proofReference, 0, 255),
                ]);

                return [$locked->fresh(), false];
            }

            if ($action === 'manual_confirm_processed') {
                if (in_array($locked->resolution, [
                    'accepted_gateway_amount', 'manual_confirmed_processed',
                    'correction_dismissed_with_proof',
                ], true)) {
                    throw new PaymentException(
                        'This refund has already been resolved and cannot be manually confirmed again.',
                        409,
                    );
                }
                if (!$isNoIdInFlight) {
                    throw new PaymentException(
                        $locked->gateway_refund_reference
                            ? 'This refund has a stored gateway refund id; refresh its status from the gateway instead of confirming manually.'
                            : 'Only an in-flight refund with no stored gateway refund id can be confirmed manually.',
                        409,
                    );
                }
                if (!$proofConfirmed || trim((string) $proofReference) === '') {
                    throw new PaymentException(
                        'Manual confirmation requires proof from the gateway that the refund was '
                        . 'processed (proof_confirmed=true and a proof_reference, e.g. the gateway '
                        . 'dashboard refund reference).',
                        422,
                    );
                }

                // Manual confirmation proves the ORIGINAL entry
                // processed. Processed duplicates are separate
                // gateway money on top: settle total = original +
                // processed duplicates (dismissed duplicates
                // excluded, pending duplicates stay flagged and
                // reserved), allocated across every processed entry
                // so no duplicate closes accounted at zero.
                $entries = $ledgerTotals['entries'];
                $originalEntry = $entries
                    ->filter(fn (GatewayRefundEntry $e) => $e->isOriginal())
                    ->sortBy(fn (GatewayRefundEntry $e) => [
                        $e->status === GatewayRefundEntry::STATUS_PROCESSED ? 0
                            : ($e->status === GatewayRefundEntry::STATUS_PENDING ? 1 : 2),
                        $e->id,
                    ])->first();
                $duplicateProcessedKobo = (int) $entries
                    ->filter(fn (GatewayRefundEntry $e) => !$e->isOriginal()
                        && $e->status === GatewayRefundEntry::STATUS_PROCESSED)
                    ->sum(fn (GatewayRefundEntry $e) => $e->effectiveProcessedKobo());
                // Pin the original figure where gateway truth is
                // known: a processed original entry, else (with no
                // ledger entries) the stored gateway amount. With
                // neither, a manual figure is pinned to at most the
                // requested refund amount — it can never invent a
                // larger original settlement.
                $knownOriginalKobo = null;
                if ($originalEntry
                    && $originalEntry->status === GatewayRefundEntry::STATUS_PROCESSED
                    && !$originalEntry->isDismissed()) {
                    $knownOriginalKobo = $originalEntry->amountKobo();
                } elseif ($locked->gateway_amount !== null
                    && !$entries->contains(
                        fn (GatewayRefundEntry $e) => !$e->isOriginal()
                            && $e->status !== GatewayRefundEntry::STATUS_FAILED
                    )) {
                    // No duplicate component: the stored gateway
                    // amount is the original figure (legacy scalar
                    // or pending-max original), pinned.
                    $knownOriginalKobo = PaymentService::kobo($locked->gateway_amount);
                }
                if ($knownOriginalKobo !== null) {
                    $originalKobo = $knownOriginalKobo;
                    if ($manualAmount !== null
                        && PaymentService::kobo($manualAmount) !== $originalKobo
                        && PaymentService::kobo($manualAmount)
                            !== $originalKobo + $duplicateProcessedKobo) {
                        throw new PaymentException(
                            'The gateway amount for this refund is NGN '
                            . PaymentService::naira($originalKobo + $duplicateProcessedKobo)
                            . ' (original NGN ' . PaymentService::naira($originalKobo)
                            . ' plus processed duplicates NGN '
                            . PaymentService::naira($duplicateProcessedKobo)
                            . '); manual confirmation is pinned to that amount and cannot settle at NGN '
                            . PaymentService::naira(PaymentService::kobo($manualAmount)) . '.',
                            422,
                        );
                    }
                } else {
                    // A supplied figure is the original entry amount,
                    // unless it exactly equals original-requested +
                    // duplicates, in which case it is the total.
                    $originalKobo = $manualAmount !== null
                        ? PaymentService::kobo($manualAmount)
                        : PaymentService::kobo($locked->amount);
                    if ($duplicateProcessedKobo > 0
                        && $originalKobo === PaymentService::kobo($locked->amount)
                            + $duplicateProcessedKobo) {
                        $originalKobo = PaymentService::kobo($locked->amount);
                    }
                    if ($originalKobo > PaymentService::kobo($locked->amount)) {
                        throw new PaymentException(
                            'Manual confirmation without a stored gateway amount is pinned to at most '
                            . 'the refund amount of NGN '
                            . PaymentService::naira(PaymentService::kobo($locked->amount))
                            . ' for the original entry (processed duplicates of NGN '
                            . PaymentService::naira($duplicateProcessedKobo)
                            . ' settle on top) and cannot settle the original at NGN '
                            . PaymentService::naira($originalKobo) . '.',
                            422,
                        );
                    }
                }
                // duplicateProcessedKobo is effective: dismissed
                // duplicates contribute only their accounted part.
                $amountKobo = $originalKobo + $duplicateProcessedKobo;
                $this->assertAcceptableAmount(
                    $locked,
                    $amountKobo,
                    $hasFlaggedRecord || $duplicateProcessedKobo > 0,
                );

                // Write through the ledger on the original entry
                // itself (converting a pending/failed original, or
                // creating a manual entry when none exists) — never
                // a second entry double-counting the original.
                $this->ledger->recordSignal([
                    'refund' => $locked,
                    'payment' => $locked->payment()->first(),
                    'gateway' => $locked->gateway,
                    'entry_id' => $originalEntry?->gateway_entry_id,
                    'note_refund_id' => $locked->id,
                    'outcome' => 'processed',
                    'amount_kobo' => $originalKobo,
                    'source' => 'manual',
                    'kind' => $originalEntry
                        ? $originalEntry->kind
                        : GatewayRefundEntry::KIND_MANUAL,
                    'force_supersede_resolution' => true,
                    'raw' => [
                        'proof_reference' => mb_substr((string) $proofReference, 0, 255),
                    ],
                ]);
                $locked->update([
                    'amount' => PaymentService::naira($amountKobo),
                    'gateway_processed_confirmed_at' => now(),
                    'resolution' => 'manual_confirmed_processed',
                    'failure_reason' => null,
                    'claim_token' => null,
                    'claim_claimed_at' => null,
                ]);
                $this->ledger->syncRefund($locked);
                $this->audit('refund.manual_confirmed_processed', $locked, $admin->id, [
                    'proof_reference' => mb_substr((string) $proofReference, 0, 255),
                    'confirmed_amount' => PaymentService::naira($amountKobo),
                    'original_amount' => PaymentService::naira($originalKobo),
                    'duplicate_processed_amount' => PaymentService::naira($duplicateProcessedKobo),
                ]);

                return [$locked->fresh(), true];
            }

            // accept_gateway_amount / accept_original_only
            if ($isCorrection) {
                if ($action === 'accept_original_only') {
                    $originalKobo = (int) $ledgerTotals['entries']
                        ->filter(fn (GatewayRefundEntry $e) => $e->isOriginal())
                        ->sum(fn (GatewayRefundEntry $e) => $e->effectiveProcessedKobo());
                    $hasProcessedOriginal = $ledgerTotals['entries']
                        ->contains(fn (GatewayRefundEntry $e) => $e->isOriginal()
                            && $e->status === GatewayRefundEntry::STATUS_PROCESSED
                            && !$e->isDismissed());
                    if ($originalKobo < 0
                        || ($originalKobo === 0 && !$hasProcessedOriginal)) {
                        throw new PaymentException(
                            'The original gateway entry has no processed amount to accept.',
                            422,
                        );
                    }
                    // Zero is a truthful processed total (correction
                    // to zero): accepting it reverses the original
                    // accounting; any duplicate stays flagged.

                    return [$this->adjustPostSettlementCorrection(
                        $admin, $locked, $originalKobo, originalOnly: true,
                    ), false];
                }

                return [$this->adjustPostSettlementCorrection($admin, $locked), false];
            }
            if (!$isMismatchCandidate) {
                throw new PaymentException('This refund has no unresolved amount mismatch.', 409);
            }

            // Accept settles PROCESSED entries only: a still-pending
            // duplicate component stays reserved and flagged, never
            // settled pre-confirmation.
            // accept_original_only settles the original entry's
            // processed total only: a processed duplicate stays
            // unaccounted, flagged and reserved with its own
            // adjust/accept/dismiss exit, never over-accounted
            // into the original settlement.
            $originalOnlyKobo = $action === 'accept_original_only'
                && $ledgerTotals['entries']->isNotEmpty()
                ? (int) $ledgerTotals['entries']
                    ->filter(fn (GatewayRefundEntry $e) => $e->isOriginal())
                    ->sum(fn (GatewayRefundEntry $e) => $e->effectiveProcessedKobo())
                : null;
            $gatewayAmountKobo = $originalOnlyKobo
                ?? ($ledgerTotals['entries']->isNotEmpty()
                    ? $ledgerTotals['processed']
                    : PaymentService::kobo($locked->gateway_amount));
            $duplicateUnaccountedKobo = $action === 'accept_original_only'
                ? max(0, $ledgerTotals['processed'] - $gatewayAmountKobo)
                : 0;
            $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
            if (!$payment) {
                throw new PaymentException('The payment for this refund no longer exists.', 422);
            }
            if (!$locked->isParkedMismatch()) {
                // Pending mismatch (or no stored confirmation at all):
                // the gateway has not confirmed money left, so
                // accepting would settle accounting pre-confirmation.
                throw new PaymentException(
                    'The gateway has not confirmed this refund as processed, so the gateway amount '
                    . 'cannot be accepted yet. Refresh the refund status until the gateway confirms '
                    . 'the outcome, or resolve it with proof from the gateway dashboard.',
                    422,
                );
            }
            if ($gatewayAmountKobo < 0) {
                throw new PaymentException(
                    'The gateway amount is negative and cannot be accepted. '
                    . 'Verify it in the gateway dashboard, or dismiss it with proof.',
                    422,
                );
            }
            // A processed gateway total of zero is accept-able: it
            // settles at zero accounting (no money left), reversing
            // nothing and releasing the reservation truthfully.
            if (!$hasFlaggedRecord
                && ($gatewayAmountKobo > PaymentService::kobo($payment->amount)
                    || $gatewayAmountKobo > $this->refundableKobo($payment, $locked->id))) {
                throw new PaymentException(
                    'Accepting the gateway amount of NGN ' . PaymentService::naira($gatewayAmountKobo)
                    . ' would exceed the refundable balance of the payment given other refunds. '
                    . 'Resolve those first, or verify the amount in the gateway dashboard.',
                    422,
                );
            }

            // Adjust the refund to the processed amount that
            // actually left; the exactly-once processed transition
            // applies accounting and allocates it across entries.
            $locked->update([
                'amount' => PaymentService::naira($gatewayAmountKobo),
                // With a processed duplicate still unaccounted the
                // refund remains an unresolved correction (resolution
                // null, gateway total includes the duplicate) so the
                // duplicate keeps a truthful flagged exit.
                'resolution' => $duplicateUnaccountedKobo > 0
                    ? null : 'accepted_gateway_amount',
                'failure_reason' => $duplicateUnaccountedKobo > 0
                    ? 'Original gateway refund accepted; a duplicate gateway refund of NGN '
                        . PaymentService::naira($duplicateUnaccountedKobo)
                        . ' remains unaccounted and flagged for review.'
                    : null,
                'claim_token' => null,
                'claim_claimed_at' => null,
            ]);
            $this->ledger->syncRefund($locked);
            if ($duplicateUnaccountedKobo > 0) {
                // syncRefund derives the gateway total; keep the
                // duplicate warning as the failure reason.
                $locked->update([
                    'failure_reason' => 'Original gateway refund accepted; a duplicate gateway refund of NGN '
                        . PaymentService::naira($duplicateUnaccountedKobo)
                        . ' remains unaccounted and flagged for review.',
                ]);
            }
            $this->audit(
                $action === 'accept_original_only'
                    ? 'refund.mismatch_accepted_original_only'
                    : 'refund.mismatch_accepted',
                $locked, $admin->id,
            );

            return [$locked->fresh(), true];
        });

        if ($needsApplyProcessed) {
            $processed = $this->applyProcessed($settled, [
                'outcome' => 'processed',
                'amount_kobo' => PaymentService::kobo($settled->amount),
                'reference' => $settled->gateway_refund_reference,
                'raw' => $settled->gateway_response ?? [],
            ], $admin->id, 'mismatch_resolution');
            if ($processed->status !== Refund::STATUS_PROCESSED) {
                throw new PaymentException(
                    'This refund changed state while being resolved and was not settled; review it before resolving again.',
                    409,
                );
            }
            $this->resolveRefundReconciliations(
                $processed, 'resolved_adjusted', $admin->id,
                'Gateway total accepted on the refund; accounting adjusted.',
                onlyProcessedEntries: true,
            );

            return $processed->fresh() ?? $processed;
        }

        return $settled;
        });
    }

    /**
     * Accept a post-settlement correction: adjust accounting by the
     * delta between the accounted amount and the gateway total, so
     * total accounted equals gateway truth exactly once. The invoice
     * credited portion follows the excess-first allocation over the
     * new processed total (recomputed chronologically for every
     * processed refund on the payment), payment.refunded_amount
     * becomes the new total (even past the payment amount — flagged
     * truth), and the receipt void state follows the new total.
     * Must be called inside a transaction with the refund locked.
     */
    private function adjustPostSettlementCorrection(User $admin, Refund $locked, ?int $targetAmountKobo = null, bool $originalOnly = false): Refund
    {
        $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
        if (!$payment) {
            throw new PaymentException('The payment for this refund no longer exists.', 422);
        }

        $this->ledger->ensureOriginalEntry($locked);
        $ledgerTotals = $this->ledger->totals($locked);
        $oldAmountKobo = PaymentService::kobo($locked->amount);
        $newAmountKobo = $targetAmountKobo
            ?? ($ledgerTotals['entries']->isNotEmpty()
                ? $ledgerTotals['processed']
                : PaymentService::kobo($locked->gateway_amount));
        $duplicateUnaccountedKobo = $originalOnly
            ? max(0, $ledgerTotals['processed'] - $newAmountKobo) : 0;
        if ($newAmountKobo < 0) {
            throw new PaymentException(
                'The gateway total is negative and cannot be accepted. '
                . 'Verify it in the gateway dashboard, or dismiss the correction with proof.',
                422,
            );
        }
        // Correction to zero is accept-able and reverses accounting
        // to zero below (credited allocation, invoice paid state and
        // receipt void state all follow the new total); dismissing
        // it with proof remains the alternative exit.

        $processedRefunds = Refund::where('payment_id', $payment->id)
            ->where('status', Refund::STATUS_PROCESSED)
            ->orderByRaw('processed_at IS NULL')
            ->orderBy('processed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $priorTotalKobo = (int) $processedRefunds
            ->sum(fn (Refund $r) => PaymentService::kobo($r->amount));
        $newTotalKobo = $priorTotalKobo - $oldAmountKobo + $newAmountKobo;

        $excessKobo = $payment->excessKobo();
        $creditedCapKobo = $payment->creditedKobo();
        $creditedTotal = fn (int $totalKobo): int => max(0, min(
            $creditedCapKobo,
            $totalKobo - $excessKobo,
        ));
        $deltaCreditedKobo = $creditedTotal($newTotalKobo) - $creditedTotal($priorTotalKobo);

        $cas = Refund::whereKey($locked->id)
            ->where('status', Refund::STATUS_PROCESSED)
            ->where('amount', $locked->amount)
            ->where(fn ($q) => $locked->resolution === null
                ? $q->whereNull('resolution')
                : $q->where('resolution', $locked->resolution))
            ->update([
                'amount' => PaymentService::naira($newAmountKobo),
                'resolution' => $duplicateUnaccountedKobo > 0
                    ? null : 'accepted_gateway_amount',
                'failure_reason' => $duplicateUnaccountedKobo > 0
                    ? 'Original gateway refund accepted; a duplicate gateway refund of NGN '
                        . PaymentService::naira($duplicateUnaccountedKobo)
                        . ' remains unaccounted and flagged for review.'
                    : null,
                'claim_token' => null,
                'claim_claimed_at' => null,
                'updated_at' => now(),
            ]);
        if ($cas !== 1) {
            throw new PaymentException(
                'This refund changed state while being resolved; review it before resolving again.',
                409,
            );
        }
        $locked->refresh();

        // Recompute the excess-first credited allocation over the
        // corrected total, chronologically, so each refund's
        // credited_amount stays truthful and sums to the new
        // credited total.
        $cumulativeKobo = 0;
        foreach ($processedRefunds as $processedRefund) {
            $refundAmountKobo = $processedRefund->id === $locked->id
                ? $newAmountKobo
                : PaymentService::kobo($processedRefund->amount);
            $portionKobo = $creditedTotal($cumulativeKobo + $refundAmountKobo)
                - $creditedTotal($cumulativeKobo);
            $cumulativeKobo += $refundAmountKobo;
            if (PaymentService::kobo($processedRefund->credited_amount ?? 0) !== $portionKobo
                || $processedRefund->credited_amount === null) {
                $processedRefund->update([
                    'credited_amount' => PaymentService::naira($portionKobo),
                ]);
            }
        }

        $payment->update(['refunded_amount' => PaymentService::naira($newTotalKobo)]);

        if ($locked->invoice_id && $deltaCreditedKobo !== 0) {
            $invoice = Invoice::whereKey($locked->invoice_id)->lockForUpdate()->first();
            if ($invoice) {
                $paidKobo = max(0, min(
                    PaymentService::kobo($invoice->amount),
                    PaymentService::kobo($invoice->paid_amount ?? 0) - $deltaCreditedKobo,
                ));
                $fullyPaid = $paidKobo >= PaymentService::kobo($invoice->amount)
                    && PaymentService::kobo($invoice->amount) > 0;
                $invoice->update([
                    'paid_amount' => PaymentService::naira($paidKobo),
                    'status' => $fullyPaid ? 'paid' : ($paidKobo > 0 ? 'partial' : 'pending'),
                    'paid_at' => $fullyPaid ? ($invoice->paid_at ?? now()) : null,
                ]);
            }
        }

        $receipt = Receipt::where('payment_id', $payment->id)->lockForUpdate()->first();
        if ($receipt) {
            if ($newTotalKobo >= PaymentService::kobo($payment->amount)
                && PaymentService::kobo($payment->amount) > 0
                && !$receipt->isVoided()) {
                $receipt->update([
                    'voided_at' => now(),
                    'void_reason' => 'Payment fully refunded (refund #' . $locked->id . ').',
                ]);
            } elseif ($newTotalKobo < PaymentService::kobo($payment->amount)
                && $receipt->isVoided()
                && str_starts_with((string) $receipt->void_reason, 'Payment fully refunded')) {
                // Correction took the total back below full refund:
                // the receipt is valid again.
                $receipt->update(['voided_at' => null, 'void_reason' => null]);
            }
        }

        $this->ledger->allocateAccounted($locked, $newAmountKobo);
        $this->ledger->syncRefund($locked);
        $this->resolveRefundReconciliations(
            $locked, 'resolved_adjusted', $admin->id,
            'Gateway total accepted; accounting adjusted by NGN '
                . PaymentService::naira($newAmountKobo - $oldAmountKobo) . '.',
            onlyProcessedEntries: true,
        );
        $this->closeAccountedUnclaimedRecords($locked);
        $this->flagExcessReceivable($payment, $locked, $newTotalKobo, $admin->id);
        $this->audit('refund.correction_accepted', $locked, $admin->id, [
            'previous_accounted_amount' => PaymentService::naira($oldAmountKobo),
            'gateway_total' => PaymentService::naira($newAmountKobo),
            'delta_credited_amount' => PaymentService::naira($deltaCreditedKobo),
        ]);

        return $locked->fresh();
    }

    /**
     * Close unclaimed records whose entry is now fully accounted on
     * a refund (adopted by note/reference and settled/accepted), so
     * they do not strand a block with only a dismiss exit.
     */
    private function closeAccountedUnclaimedRecords(Refund $refund): void
    {
        if (!GatewayRefundLedger::tableExists()) {
            return;
        }
        foreach ($this->ledger->entriesFor($refund) as $entry) {
            if ($entry->status !== GatewayRefundEntry::STATUS_PROCESSED
                || $entry->accountedKobo() !== $entry->amountKobo()
                || $entry->gateway_entry_id === null) {
                continue;
            }
            PaymentReconciliation::where('gateway', $refund->gateway)
                ->where('gateway_reference', (string) $entry->gateway_entry_id)
                ->whereIn('reason', ['unclaimed_gateway_refund', 'duplicate_gateway_refund'])
                ->where('status', 'flagged')
                ->where(function ($query) use ($refund) {
                    $query->whereNull('refund_id')
                        ->orWhere('refund_id', '!=', $refund->id);
                })
                ->update([
                    'status' => 'resolved_adjusted',
                    'refund_id' => $refund->id,
                    'resolved_at' => now(),
                    'resolution_reason' => 'Gateway entry claimed and accounted by its refund.',
                ]);
        }
    }

    /**
     * Admin accounting adjustment for a flagged refund-out
     * reconciliation record (the `adjust` resolve action):
     *  - linked correction/parked refund: accept its gateway total;
     *  - unclaimed/duplicate processed entry with no linked settled
     *    refund: record it as a processed system refund so total
     *    accounted equals gateway truth (invoice credited portion
     *    by excess-first allocation, receipt void on full total).
     *
     * @return array{record: PaymentReconciliation, payment: ?Payment, refund: ?Refund}
     *
     * @throws PaymentException 409 already resolved, 422 not adjustable
     */
    /**
     * Delta-only adjust of a possible duplicate: the signal is the
     * accounted weak-identity entry re-reported (now with a gateway
     * id / changed evidence) at a possibly corrected amount, so
     * accounting moves by signal - accounted only, the entry adopts
     * the gateway identity, and total accounted equals gateway
     * truth exactly once. Caller holds the graph lock.
     *
     * @return array{record: PaymentReconciliation, payment: ?Payment, refund: ?Refund}
     */
    private function adjustPossibleDuplicateDelta(
        User $admin,
        PaymentReconciliation $locked,
    ): array {
        if (($locked->payload['gateway_status'] ?? null) !== 'processed') {
            throw new PaymentException(
                'This possible-duplicate gateway refund is still pending at the gateway, '
                . 'so it cannot be adjusted into accounting yet. Wait for it to be '
                . 'processed (refresh the refund status), merge it as the same money by '
                . 'dismissing with a reason, or confirm it distinct once processed.',
                422,
            );
        }
        $candidate = GatewayRefundEntry::whereKey(
            (int) ($locked->payload['possible_duplicate_of_entry_id'] ?? 0)
        )->lockForUpdate()->first();
        if (!$candidate || $candidate->isDismissed()) {
            throw new PaymentException(
                'The accounted entry this signal may duplicate is no longer available; '
                . 'review the payment before resolving this record again.',
                409,
            );
        }
        $owner = $candidate->refund_id
            ? Refund::whereKey($candidate->refund_id)->lockForUpdate()->first()
            : null;
        if (!$owner || $owner->status !== Refund::STATUS_PROCESSED) {
            throw new PaymentException(
                'The accounted entry this signal may duplicate is not on a settled refund, '
                . 'so its delta cannot be adjusted here. Merge it by dismissing with a '
                . 'reason, or confirm it is distinct money with adjust_distinct.',
                422,
            );
        }
        $signalKobo = $locked->amount === null
            ? 0 : PaymentService::kobo($locked->amount);
        $accountedBeforeKobo = $candidate->accountedKobo();
        $entryId = isset($locked->payload['gateway_refund_id'])
            && $locked->payload['gateway_refund_id'] !== null
            ? (string) $locked->payload['gateway_refund_id'] : null;
        $evidence = is_array($locked->payload['identity_evidence'] ?? null)
            ? $locked->payload['identity_evidence']
            : GatewayRefundLedger::emptyEvidence();
        if (!$this->ledger->adoptGatewayIdentity($candidate, $entryId, $evidence)) {
            throw new PaymentException(
                'This gateway entry id is already recorded against another entry; '
                . 'review it before resolving this record again.',
                409,
            );
        }
        // The entry's gateway figure becomes the signal amount; the
        // post-settlement correction adjust then moves accounting by
        // exactly the delta (including to zero).
        $candidate->update([
            'amount' => PaymentService::naira($signalKobo),
            'status' => GatewayRefundEntry::STATUS_PROCESSED,
            'resolution' => null,
            'resolved_at' => null,
            'last_seen_at' => now(),
        ]);
        $owner->update([
            'resolution' => null,
            'gateway_processed_confirmed_at' => now(),
            'failure_reason' => 'Gateway re-reported this refund at NGN '
                . PaymentService::naira($signalKobo)
                . ' under a gateway identity; accounting adjusted by the delta only.',
            'claim_token' => null,
            'claim_claimed_at' => null,
        ]);
        if ($entryId !== null
            && ($owner->gateway_refund_reference === null
                || str_starts_with((string) $owner->gateway_refund_reference, 'no-id:'))
            && !Refund::where('gateway_refund_reference', $entryId)
                ->whereKeyNot($owner->id)->exists()) {
            $owner->update(['gateway_refund_reference' => $entryId]);
        }
        $resolved = $this->adjustPostSettlementCorrection(
            $admin, $owner->fresh() ?? $owner,
        );
        $locked->update([
            'status' => 'resolved_adjusted',
            'refund_id' => $resolved->id,
            'resolved_by' => $admin->id,
            'resolved_at' => now(),
            'resolution_reason' => 'Possible duplicate adjusted by delta only (NGN '
                . PaymentService::naira($signalKobo - $accountedBeforeKobo)
                . '); gateway identity adopted by the accounted entry.',
        ]);
        $this->audit('refund.possible_duplicate_delta_adjusted', $resolved, $admin->id, [
            'reconciliation_id' => $locked->id,
            'signal_amount' => PaymentService::naira($signalKobo),
        ]);

        return [
            'record' => $locked->fresh(),
            'payment' => $resolved->payment()->first(),
            'refund' => $resolved,
        ];
    }

    /**
     * Merge exit for a possible duplicate (dismiss with a reason):
     * the admin confirms the signal is the same money as the
     * accounted weak-identity entry. Accounting does not move; the
     * entry adopts the gateway identity/evidence so replays route
     * by id and never re-flag.
     *
     * @return array{record: PaymentReconciliation, payment: ?Payment, refund: ?Refund}
     */
    public function mergePossibleDuplicate(
        User $admin,
        PaymentReconciliation $record,
        string $reason,
        ?int $expectedAmountKobo = null,
    ): array {
        if ($expectedAmountKobo === null && $record->amount !== null
            && $record->status === 'flagged') {
            throw new PaymentException(
                'expected_amount is required to merge a possible duplicate: '
                . 'send the amount reviewed so a gateway correction since '
                . 'then aborts instead of merging a different figure.',
                422,
            );
        }
        $result = $this->transact(function () use ($admin, $record, $reason, $expectedAmountKobo) {
            if ($record->payment_id) {
                $this->ledger->lockPaymentGraph((int) $record->payment_id);
            }
            $locked = PaymentReconciliation::whereKey($record->id)
                ->lockForUpdate()->first() ?? $record;
            if ($locked->status !== 'flagged') {
                throw new PaymentException(
                    "This reconciliation record has already been resolved ({$locked->status}).",
                    409,
                );
            }
            if ($expectedAmountKobo !== null
                && ($locked->amount === null
                    || PaymentService::kobo($locked->amount) !== $expectedAmountKobo)) {
                return ['error' => new PaymentException(
                    'This reconciliation record changed while being resolved (a gateway signal may have arrived); review its current amount before merging again.',
                    409,
                )];
            }
            $candidate = GatewayRefundEntry::whereKey(
                (int) ($locked->payload['possible_duplicate_of_entry_id'] ?? 0)
            )->lockForUpdate()->first();
            if (!$candidate) {
                throw new PaymentException(
                    'The accounted entry this signal may duplicate is no longer available; '
                    . 'review the payment before resolving this record again.',
                    409,
                );
            }
            $entryId = isset($locked->payload['gateway_refund_id'])
                && $locked->payload['gateway_refund_id'] !== null
                ? (string) $locked->payload['gateway_refund_id'] : null;
            $evidence = is_array($locked->payload['identity_evidence'] ?? null)
                ? $locked->payload['identity_evidence']
                : GatewayRefundLedger::emptyEvidence();
            if (!$this->ledger->adoptGatewayIdentity($candidate, $entryId, $evidence)) {
                throw new PaymentException(
                    'This gateway entry id is already recorded against another entry; '
                    . 'review it before resolving this record again.',
                    409,
                );
            }
            $owner = $candidate->refund_id
                ? Refund::find($candidate->refund_id) : null;
            if ($owner && $entryId !== null
                && ($owner->gateway_refund_reference === null
                    || str_starts_with((string) $owner->gateway_refund_reference, 'no-id:'))
                && !Refund::where('gateway_refund_reference', $entryId)
                    ->whereKeyNot($owner->id)->exists()) {
                $owner->update(['gateway_refund_reference' => $entryId]);
            }
            $locked->update([
                'status' => 'resolved_dismissed',
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
                'resolution_reason' => 'Merged as the same money as the accounted '
                    . 'manual/no-id entry: ' . $reason,
            ]);
            if ($owner) {
                $this->audit('refund.possible_duplicate_merged', $owner, $admin->id, [
                    'reconciliation_id' => $locked->id,
                ]);
            }

            return [
                'record' => $locked->fresh(),
                'payment' => $locked->payment_id
                    ? Payment::find($locked->payment_id) : null,
                'refund' => $owner,
            ];
        });
        if (isset($result['error'])) {
            throw $result['error'];
        }

        return $result;
    }

    public function adjustRefundReconciliation(
        User $admin,
        PaymentReconciliation $record,
        ?int $expectedAmountKobo = null,
        bool $distinct = false,
        ?string $expectedGatewayStatus = null,
    ): array {
        // Review guard: expected_amount / expected_gateway_status
        // are what the admin saw when they chose adjust; a gateway
        // correction since then aborts 409 (below) instead of
        // silently accounting a figure nobody reviewed.
        $snapshot = [
            'amount' => $expectedAmountKobo
                ?? ($record->amount === null ? null
                    : PaymentService::kobo($record->amount)),
            'gateway_status' => $expectedGatewayStatus
                ?? ($record->payload['gateway_status'] ?? null),
        ];
        $result = $this->transact(fn () => $this->adjustRefundReconciliationUnit(
            $admin, $record, $snapshot, $distinct,
        ));
        if (isset($result['error'])) {
            throw $result['error'];
        }

        return $result;
    }

    private function adjustRefundReconciliationUnit(
        User $admin,
        PaymentReconciliation $record,
        array $snapshot,
        bool $distinct = false,
    ): array {
        if ($record->payment_id) {
            $this->ledger->lockPaymentGraph((int) $record->payment_id);
        }
        $locked = PaymentReconciliation::whereKey($record->id)
            ->lockForUpdate()->first() ?? $record;
        // Snapshot CAS: a racing signal changed the flagged amount
        // or gateway status after the admin loaded the record.
        // Re-flag at the fresh truth (committed) and abort 409
        // instead of silently adjusting a different figure; the
        // admin re-adjusts knowingly and accounting lands once.
        $lockedAmount = $locked->amount === null ? null
            : PaymentService::kobo($locked->amount);
        if ($locked->status === 'flagged'
            && ($lockedAmount !== $snapshot['amount']
                || ($locked->payload['gateway_status'] ?? null)
                    !== $snapshot['gateway_status'])) {
            $freshEntry = $this->ledger->entryFor(
                $locked->gateway,
                isset($locked->payload['gateway_refund_id'])
                    ? (string) $locked->payload['gateway_refund_id']
                    : (string) $locked->gateway_reference,
            );
            if ($freshEntry && $locked->payment_id
                && (int) $freshEntry->payment_id === (int) $locked->payment_id
                && in_array($locked->reason, [
                    'duplicate_gateway_refund', 'unclaimed_gateway_refund',
                ], true)) {
                $locked->update([
                    'amount' => PaymentService::naira($freshEntry->amountKobo()),
                    'payload' => array_merge($locked->payload ?? [], [
                        'gateway_status' => $freshEntry->status,
                        'accounted_amount' => PaymentService::naira(
                            $freshEntry->accountedKobo()
                        ),
                    ]),
                ]);
            }

            return ['error' => new PaymentException(
                'This reconciliation record changed while being resolved (a gateway signal may have arrived); review its current amount before adjusting again.',
                409,
            )];
        }
        if ($locked->status !== 'flagged') {
            throw new PaymentException(
                "This reconciliation record has already been resolved ({$locked->status}).",
                409,
            );
        }
        if ($locked->reason === 'refund_excess_receivable') {
            throw new PaymentException(
                'This record is an excess refund receivable (the gateway refunded more '
                . 'than the payment amount); it cannot be adjusted or credited. Recover '
                . 'the excess or write it off, then dismiss the record with a reason.',
                422,
            );
        }
        if (!in_array($locked->reason, self::REFUND_RECONCILIATION_REASONS, true)) {
            throw new PaymentException(
                'This reconciliation record is not a gateway refund discrepancy; use credit, refund, or dismiss.',
                422,
            );
        }

        // Possible duplicate: adjust is delta-only against the
        // accounted weak-identity entry (never the full signal
        // amount); adjust_distinct is the explicit full-amount exit
        // and falls through to the ordinary adjust path below.
        if (!empty($locked->payload['possible_duplicate']) && !$distinct) {
            return $this->adjustPossibleDuplicateDelta($admin, $locked);
        }

        $linkedRefund = $locked->refund_id ? Refund::find($locked->refund_id) : null;
        $linkedEntry = $this->ledger->entryFor(
            $locked->gateway,
            isset($locked->payload['gateway_refund_id'])
                ? (string) $locked->payload['gateway_refund_id']
                : (string) $locked->gateway_reference,
        );
        if (empty($locked->payload['possible_duplicate'])
            && $linkedRefund
            && ($linkedEntry === null
                || ($linkedEntry->refund_id !== null
                    && (int) $linkedEntry->refund_id === (int) $linkedRefund->id))
            && ($linkedRefund->isPostSettlementCorrection()
                || $linkedRefund->isParkedMismatch())) {
            $resolved = $this->resolveMismatch($admin, $linkedRefund, 'accept_gateway_amount');

            return [
                'record' => $locked->fresh(),
                'payment' => $resolved->payment()->first(),
                'refund' => $resolved,
            ];
        }

        return DB::transaction(function () use ($admin, $locked, $distinct) {
            $record = PaymentReconciliation::whereKey($locked->id)
                ->lockForUpdate()->first() ?? $locked;
            if ($record->status !== 'flagged') {
                throw new PaymentException(
                    "This reconciliation record has already been resolved ({$record->status}).",
                    409,
                );
            }
            // The ledger entry is the truth for status/amount: a
            // duplicate amount change after flagging adjusts at the
            // entry's current processed figure, and a still-pending
            // entry can never be adjusted into accounting.
            $entry = $this->ledger->entryFor(
                $record->gateway,
                isset($record->payload['gateway_refund_id'])
                    ? (string) $record->payload['gateway_refund_id']
                    : (string) $record->gateway_reference,
            );
            // Ownership guards: adjust only entries owned by this
            // record's refund or unmatched entries on this record's
            // payment. A conflict/misrouted record pointing at a
            // sibling's entry can never steal it into a new
            // adjustment refund (double-accounting the same money);
            // its exit is dismissing the conflict record. Dismissed
            // or already-accounted entries likewise cannot be
            // adjusted again.
            if (!empty($record->payload['invalid_negative_amount'])
                || ($record->amount !== null
                    && PaymentService::kobo($record->amount) < 0)) {
                throw new PaymentException(
                    'This record flags a negative gateway figure that was rejected; '
                    . 'dismiss it with a reason instead of adjusting it into accounting.',
                    422,
                );
            }
            if ($entry) {
                if ($record->payment_id
                    && (int) $entry->payment_id !== (int) $record->payment_id) {
                    throw new PaymentException(
                        'This gateway entry belongs to a different payment; '
                        . 'resolve it on that payment or dismiss this record with a reason.',
                        422,
                    );
                }
                if ($entry->refund_id !== null
                    && (int) $entry->refund_id !== (int) ($record->refund_id ?? 0)) {
                    throw new PaymentException(
                        'This gateway entry belongs to refund #'
                        . $entry->refund_id
                        . '; resolve it on that refund or dismiss this conflict record with a reason.',
                        422,
                    );
                }
                if ($entry->isDismissed()) {
                    throw new PaymentException(
                        'This gateway entry was dismissed with proof and cannot be adjusted '
                        . 'into accounting; dismiss this record with a reason.',
                        422,
                    );
                }
                if ($entry->accountedKobo() > 0) {
                    throw new PaymentException(
                        'This gateway entry is already partly or fully accounted; '
                        . 'resolve the remaining discrepancy on its refund or dismiss this record with a reason.',
                        422,
                    );
                }
            }
            $gatewayStatus = $entry
                ? $entry->status
                : ($record->payload['gateway_status'] ?? 'processed');
            $recordAmountKobo = $entry
                ? $entry->amountKobo()
                : ($record->amount === null ? 0 : PaymentService::kobo($record->amount));
            if ($gatewayStatus === 'pending') {
                throw new PaymentException(
                    'This gateway refund is still pending at the gateway, so it cannot '
                    . 'be adjusted into accounting yet: pending money has not left and '
                    . 'may still fail or change amount. Wait for the gateway to report '
                    . 'it processed (refresh the refund status), then adjust; or dismiss '
                    . 'it with a reason and proof that no money left.',
                    422,
                );
            }
            if ($gatewayStatus !== 'processed') {
                throw new PaymentException(
                    'This gateway refund was reported ' . $gatewayStatus
                    . ', not processed, so there is no money out to adjust into '
                    . 'accounting. Dismiss it with a reason.',
                    422,
                );
            }
            if ($recordAmountKobo <= 0 || !$record->payment_id) {
                throw new PaymentException(
                    'This gateway refund discrepancy has no positive processed amount '
                    . 'on a payment to adjust into accounting. Resolve it on the refund '
                    . '(a correction to zero reverses accounting there), or dismiss it '
                    . 'with a reason.',
                    422,
                );
            }
            if (strtoupper((string) ($record->currency ?: 'NGN')) !== 'NGN') {
                throw new PaymentException(
                    'This reconciliation record is not in NGN and cannot be adjusted as NGN. '
                    . 'Handle it in the gateway dashboard and dismiss the record with a reason.',
                    422,
                );
            }

            $payment = Payment::whereKey($record->payment_id)->lockForUpdate()->first();
            if (!$payment) {
                throw new PaymentException('The payment for this record no longer exists.', 422);
            }
            $amountKobo = $recordAmountKobo;
            $priorTotalKobo = (int) Refund::where('payment_id', $payment->id)
                ->where('status', Refund::STATUS_PROCESSED)
                ->pluck('amount')
                ->sum(fn ($amount) => PaymentService::kobo($amount));
            $newTotalKobo = $priorTotalKobo + $amountKobo;
            $excessKobo = $payment->excessKobo();
            $creditedCapKobo = $payment->creditedKobo();
            $creditedTotal = fn (int $totalKobo): int => max(0, min(
                $creditedCapKobo,
                $totalKobo - $excessKobo,
            ));
            $deltaCreditedKobo = $creditedTotal($newTotalKobo)
                - $creditedTotal($priorTotalKobo);

            // adjust_distinct of a no-id possible duplicate: the
            // new accounted entry gets a synthetic `no-id:`
            // identity (never the `no-id-possible:` record
            // reference), so weak-identity search and retained
            // matching can see it exactly like any adjusted no-id
            // entry; its signal evidence is retained below.
            $signalEvidence = is_array($record->payload['identity_evidence'] ?? null)
                ? $record->payload['identity_evidence']
                : GatewayRefundLedger::emptyEvidence();
            $adjustReference = !empty($record->payload['possible_duplicate'])
                && !empty($record->payload['gateway_refund_id'])
                ? (string) $record->payload['gateway_refund_id']
                : (!empty($record->payload['possible_duplicate'])
                    ? 'no-id:' . sha1(json_encode([
                        $record->gateway, (int) $payment->id,
                        (string) $record->gateway_reference, $signalEvidence,
                    ]))
                    : (string) $record->gateway_reference);
            $referenceTaken = Refund::where('gateway_refund_reference', $adjustReference)
                ->exists();
            $refund = Refund::create([
                'payment_id' => $payment->id,
                'invoice_id' => $payment->invoice_id,
                'requested_by' => $admin->id,
                'amount' => PaymentService::naira($amountKobo),
                'currency' => 'NGN',
                'reason' => 'Reconciliation adjustment: unclaimed/duplicate gateway refund '
                    . $adjustReference . ' accounted as processed.',
                'status' => Refund::STATUS_PROCESSED,
                'gateway' => $record->gateway,
                'gateway_refund_reference' => $referenceTaken
                    ? null : $adjustReference,
                'gateway_amount' => PaymentService::naira($amountKobo),
                'gateway_processed_confirmed_at' => now(),
                'processed_at' => now(),
                'credited_amount' => PaymentService::naira($deltaCreditedKobo),
                'resolution' => 'reconciliation_adjusted',
                'idempotency_key' => 'reconciliation-adjust:' . $record->id,
            ]);

            $payment->update(['refunded_amount' => PaymentService::naira($newTotalKobo)]);
            if ($payment->invoice_id && $deltaCreditedKobo > 0) {
                $invoice = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->first();
                if ($invoice) {
                    $paidKobo = max(0, PaymentService::kobo($invoice->paid_amount ?? 0)
                        - $deltaCreditedKobo);
                    $fullyPaid = $paidKobo >= PaymentService::kobo($invoice->amount)
                        && PaymentService::kobo($invoice->amount) > 0;
                    $invoice->update([
                        'paid_amount' => PaymentService::naira($paidKobo),
                        'status' => $fullyPaid ? 'paid' : ($paidKobo > 0 ? 'partial' : 'pending'),
                        'paid_at' => $fullyPaid ? $invoice->paid_at : null,
                    ]);
                }
            }
            if ($newTotalKobo >= PaymentService::kobo($payment->amount)
                && PaymentService::kobo($payment->amount) > 0) {
                $receipt = Receipt::where('payment_id', $payment->id)->lockForUpdate()->first();
                if ($receipt && !$receipt->isVoided()) {
                    $receipt->update([
                        'voided_at' => now(),
                        'void_reason' => 'Payment fully refunded (refund #' . $refund->id . ').',
                    ]);
                }
            }

            // Attach the ledger entry to the adjustment refund as
            // its accounted original entry.
            if ($entry) {
                $previousOwnerId = $entry->refund_id;
                // CAS: only an unaccounted, unresolved, processed
                // entry can be adjusted into accounting exactly once.
                $entryCas = GatewayRefundEntry::whereKey($entry->id)
                    ->where('status', GatewayRefundEntry::STATUS_PROCESSED)
                    ->where('accounted_amount', 0)
                    ->whereNull('resolution')
                    ->update([
                        'refund_id' => $refund->id,
                        'kind' => GatewayRefundEntry::KIND_ORIGINAL,
                        'accounted_amount' => PaymentService::naira($amountKobo),
                        'resolution' => 'accepted',
                        'resolved_at' => now(),
                        'source' => 'manual',
                        'last_seen_at' => now(),
                        'updated_at' => now(),
                    ]);
                if ($entryCas !== 1) {
                    throw new PaymentException(
                        'This gateway entry changed state while being adjusted; review it before resolving again.',
                        409,
                    );
                }
                $entry->refresh();
                $this->ledger->retainEvidence($entry, $signalEvidence);
                if ($previousOwnerId && (int) $previousOwnerId !== (int) $refund->id) {
                    $previousOwner = Refund::find($previousOwnerId);
                    if ($previousOwner) {
                        $this->ledger->syncRefund($previousOwner);
                    }
                }
            } else {
                $minted = $this->ledger->recordSignal([
                    'refund' => $refund,
                    'payment' => $payment,
                    'gateway' => $record->gateway,
                    'entry_id' => $adjustReference,
                    'note_refund_id' => $refund->id,
                    'outcome' => 'processed',
                    'amount_kobo' => $amountKobo,
                    'source' => 'manual',
                    'kind' => GatewayRefundEntry::KIND_ORIGINAL,
                    'raw' => ['reconciliation_id' => $record->id],
                ]);
                // Retained signal evidence: a later replay or
                // gateway-id arrival matches/flags THIS entry by
                // its evidence, not merely by amount.
                if (!empty($minted['entry'])) {
                    $this->ledger->retainEvidence(
                        $minted['entry'], $signalEvidence,
                    );
                }
                $this->ledger->allocateAccounted($refund, $amountKobo);
                $this->ledger->markEntriesResolved($refund, 'accepted');
            }
            $this->ledger->syncRefund($refund);

            $recordCas = PaymentReconciliation::whereKey($record->id)
                ->where('status', 'flagged')
                ->update([
                    'status' => 'resolved_adjusted',
                    'refund_id' => $refund->id,
                    'resolved_by' => $admin->id,
                    'resolved_at' => now(),
                    'resolution_reason' => 'Accounted as a processed refund adjustment.',
                    'updated_at' => now(),
                ]);
            if ($recordCas !== 1) {
                throw new PaymentException(
                    'This reconciliation record changed state while being adjusted; review it before resolving again.',
                    409,
                );
            }
            $record->refresh();
            $this->closeAccountedUnclaimedRecords($refund);
            $this->flagExcessReceivable($payment, $refund, $newTotalKobo, $admin->id);
            $this->audit('refund.reconciliation_adjusted', $refund, $admin->id, [
                'reconciliation_id' => $record->id,
                'adjusted_amount' => PaymentService::naira($amountKobo),
            ]);

            return [
                'record' => $record->fresh(),
                'payment' => $payment->fresh(),
                'refund' => $refund->fresh(),
            ];
        });
    }

    /**
     * Cap check shared by manual confirmation: the settled amount
     * must be positive, within the payment amount, and within the
     * refundable balance given other refunds' effective reservations
     * — unless a flagged gateway discrepancy proves the gateway
     * already took more, in which case accounting follows the
     * flagged truth.
     *
     * @throws PaymentException 422
     */
    private function assertAcceptableAmount(Refund $locked, int $amountKobo, bool $allowFlaggedExcess = false): void
    {
        $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();
        if (!$payment) {
            throw new PaymentException('The payment for this refund no longer exists.', 422);
        }
        if ($amountKobo <= 0
            || (!$allowFlaggedExcess && $amountKobo > PaymentService::kobo($payment->amount))) {
            throw new PaymentException(
                'The confirmed amount of NGN ' . PaymentService::naira($amountKobo)
                . ' is outside the payment amount of NGN '
                . PaymentService::naira(PaymentService::kobo($payment->amount))
                . ' and cannot be accepted. Verify it in the gateway dashboard.',
                422,
            );
        }
        if (!$allowFlaggedExcess
            && $amountKobo > $this->refundableKobo($payment, $locked->id)) {
            throw new PaymentException(
                'Confirming this amount would exceed the refundable balance of the payment '
                . 'given other refunds. Resolve those first.',
                422,
            );
        }
    }

    /**
     * Scheduler sweep: refresh in-flight refunds (approved/processing)
     * whose gateway outcome is unconfirmed. No-op without secrets.
     */
    public function refreshStale(int $limit = 50): int
    {
        $refunds = Refund::whereIn('status', [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $checked = 0;
        foreach ($refunds as $refund) {
            if (!config("services.{$refund->gateway}.secret_key")) {
                continue;
            }
            try {
                $this->refresh(null, $refund);
                $checked++;
            } catch (\Throwable $e) {
                Log::warning('Stale refund refresh failed', [
                    'refund_id' => $refund->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $checked;
    }

    /**
     * Audit refund transitions without secrets or raw gateway payloads.
     * Auditing must never break the refund flow itself.
     */
    private function audit(string $action, Refund $refund, ?int $actorId, array $extra = []): void
    {
        try {
            AuditLog::create([
                'user_id' => $actorId,
                'action' => $action,
                'model_type' => Refund::class,
                'model_id' => $refund->id,
                'new_values' => array_merge([
                    'payment_id' => $refund->payment_id,
                    'invoice_id' => $refund->invoice_id,
                    'amount' => PaymentService::naira(PaymentService::kobo($refund->amount)),
                    'currency' => $refund->currency,
                    'gateway' => $refund->gateway,
                    'status' => $refund->status,
                    'gateway_refund_reference' => $refund->gateway_refund_reference,
                ], $extra),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Refund audit log write failed', ['error' => $e->getMessage()]);
        }
    }
}

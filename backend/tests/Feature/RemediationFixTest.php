<?php

namespace Tests\Feature;

use App\Jobs\RefreshStalePaymentsJob;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the remediation re-probe money P1s:
 *  1. pending mismatch never parks/settles or overwrites parked amount
 *  2. processed correction re-parks; total out never exceeds payment
 *  3. proof-of-absence match selection (failed vs non-failed, siblings)
 *  4. superseded-reference second success, resolve currency,
 *     unplantable system idempotency keys, no-id manual confirmation
 *  5. backfill chronological netting incl. refunds (migration 000091)
 *  6. stale-payment sweep rotation (no starvation)
 * All gateway traffic is Http::fake'd; no real charges or refunds.
 */
class RemediationFixTest extends TestCase
{
    // ------------------------------------------------------------------
    // 1. Pending mismatch
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function pending_mismatch_does_not_park_settle_or_overwrite(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        // Gateway accepts but reports a PENDING refund of 15k.
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 910001, 'amount' => 1500000, 'status' => 'pending'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.amount_mismatch', false)
            ->assertJsonPath('data.pending_amount_mismatch', true);

        $refund = Refund::find($refundId);
        $this->assertFalse($refund->isParkedMismatch());
        $this->assertTrue($refund->isPendingMismatch());
        $this->assertSame('15000.00', (string) $refund->gateway_amount);
        $this->assertNull($refund->gateway_processed_confirmed_at);

        // Accept pre-confirmation is refused; accounting untouched.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($refundId)->status);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        // A later pending signal for 45k RAISES the recorded
        // gateway amount: pending reservation is the maximum seen,
        // never first-wins (see AdjacentRemediationTest).
        $this->postPaystackWebhook([
            'event' => 'refund.pending',
            'data' => [
                'id' => 910001, 'amount' => 4500000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $refund = Refund::find($refundId);
        $this->assertSame('45000.00', (string) $refund->gateway_amount);
        $this->assertFalse($refund->isParkedMismatch());
        $this->assertTrue($refund->isPendingMismatch());

        // 45k reserved on a 50k payment: a new 10k refund is refused.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 10000,
                'reason' => 'Over-claim against raised pending reservation.',
            ])->assertStatus(422);

        // Processed confirmation at 15k parks at the processed
        // truth; only then accept settles.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 910001, 'amount' => 1500000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertNotNull($refund->gateway_processed_confirmed_at);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00');
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function pending_mismatch_larger_than_request_reserves_gateway_amount(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 910002, 'amount' => 4500000, 'status' => 'pending'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")->assertOk();

        // 45k may leave: only 5k remains refundable, so 10k is refused.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 10000,
                'reason' => 'Over-claim against pending mismatch.',
            ])->assertStatus(422);

        // If it then fails, no money left: cap fully released.
        $this->postPaystackWebhook([
            'event' => 'refund.failed',
            'data' => [
                'id' => 910002, 'amount' => 4500000, 'status' => 'failed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_FAILED, $refund->status);
        $this->assertNull($refund->gateway_amount);
        $this->requestRefund($token, $payment->id, 50000);
    }

    // ------------------------------------------------------------------
    // 2. Parked correction
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function processed_correction_reparks_and_caps_total_out(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 910101, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());
        $this->assertSame('15000.00', (string) Refund::find($refundId)->gateway_amount);

        // Pending signal must not mutate the parked amount.
        $this->postPaystackWebhook([
            'event' => 'refund.pending',
            'data' => [
                'id' => 910101, 'amount' => 4500000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertSame('15000.00', (string) Refund::find($refundId)->gateway_amount);

        // Authoritative processed correction to 20k re-parks.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 910101, 'amount' => 2000000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('20000.00', (string) $refund->gateway_amount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'refund.mismatch_corrected']);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        // While parked at 20k, a new 35k refund would take total out
        // to 55k on a 50k payment: refused at request time.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 35000,
                'reason' => 'Would exceed payment with corrected park.',
            ])->assertStatus(422);

        // Accept settles at the corrected 20k; 30k remains, 35k does not.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.amount', '20000.00')
            ->assertJsonPath('data.status', 'processed');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 35000,
                'reason' => 'Still exceeds after corrected accept.',
            ])->assertStatus(422);
        $this->requestRefund($token, $payment->id, 30000);
    }

    // ------------------------------------------------------------------
    // 3. Proof-of-absence match selection
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function failed_match_does_not_discard_unclaimed_blocker(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);
        $admin = $this->adminHeaders();

        $posts = 0;
        Http::fake(function ($request) use (&$posts, $refundId) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response(['status' => true, 'data' => [
                    'id' => 910203, 'amount' => $request['amount'], 'status' => 'pending',
                ]], 200);
            }

            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [
                // Our attempt, definitively failed.
                ['id' => 910201, 'amount' => 2000000, 'status' => 'failed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
                // Unclaimed processed refund: money already left.
                ['id' => 910202, 'amount' => 1200000, 'status' => 'processed'],
            ] : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });

        // Refresh must not adopt the failure and release the cap.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);
        $this->assertSame(Refund::STATUS_APPROVED, Refund::find($refundId)->status);

        // Retry (re-issue over the processed 12k) is blocked, no POST.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);
        $this->assertSame(Refund::STATUS_APPROVED, Refund::find($refundId)->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicate_merchant_note_prefers_processed_over_failed(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);

        Http::fake(function ($request) use ($refundId) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [
                ['id' => 910211, 'amount' => 2000000, 'status' => 'failed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
                ['id' => 910212, 'amount' => 2000000, 'status' => 'processed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
            ] : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function failed_or_rejected_sibling_claim_does_not_prove_absence(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);
        // Sibling that reached failed but whose gateway refund
        // actually processed 12k (stored reference claims it).
        $sibling = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 12000, 'currency' => 'NGN',
            'reason' => 'Sibling refund.', 'status' => Refund::STATUS_FAILED,
            'gateway' => 'paystack', 'gateway_refund_reference' => '910221',
        ]);
        $admin = $this->adminHeaders();

        $posts = 0;
        $listItem = ['id' => 910221, 'amount' => 1200000, 'status' => 'processed'];
        Http::fake(function ($request) use (&$posts, &$listItem) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response(['status' => true, 'data' => [
                    'id' => 910222, 'amount' => $request['amount'], 'status' => 'pending',
                ]], 200);
            }

            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return Http::response(['status' => true,
                'data' => (($query['page'] ?? '1') === '1') ? [$listItem] : [],
                'meta' => ['pageCount' => 1]], 200);
        });

        // Claimed only by a failed sibling: blocks re-issue.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);

        // Same via merchant_note naming the failed sibling.
        $listItem = ['id' => 910223, 'amount' => 1200000, 'status' => 'processed',
            'merchant_note' => 'Refund #' . $sibling->id . ': sibling'];
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);

        // The sibling entries were routed to the sibling, which is
        // now parked at their summed total (24k) and blocks the
        // payment until resolved. Accepting the sibling's gateway
        // total accounts it, and retry may then issue exactly once.
        $this->assertTrue($sibling->fresh()->isParkedMismatch());
        $this->assertSame('24000.00', (string) $sibling->fresh()->gateway_amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$sibling->id}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '24000.00');
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $this->assertSame(1, $posts);
    }

    // ------------------------------------------------------------------
    // 4. Superseded reference, currency, idempotency, no-id confirm
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function superseded_second_success_creates_reconciliation_and_excess_refund(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(50000);
        $payment = $this->makePendingPayment($user, $invoice, 30000);
        $oldReference = 'PAY-OLDCHECKOUT01';
        $payment->update(['previous_gateway_references' => [$oldReference]]);

        // Current (capped) checkout settles first.
        $this->postPaystackWebhook(['event' => 'charge.success', 'data' => [
            'reference' => $payment->gateway_reference, 'amount' => 3000000,
            'currency' => 'NGN', 'status' => 'success',
        ]])->assertOk();
        $this->assertSame('successful', $payment->fresh()->status);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        // Replay of the settling reference: deduped no-op.
        $this->postPaystackWebhook(['event' => 'charge.success', 'data' => [
            'reference' => $payment->gateway_reference, 'amount' => 3000000,
            'currency' => 'NGN', 'status' => 'success',
        ]])->assertOk();
        $this->assertSame(0, PaymentReconciliation::count());
        $this->assertSame(0, Refund::count());

        // Second charge on the superseded checkout: recorded + refund.
        $payload = ['event' => 'charge.success', 'data' => [
            'reference' => $oldReference, 'amount' => 5000000,
            'currency' => 'NGN', 'status' => 'success',
            'customer' => ['email' => $user->email],
        ]];
        $this->postPaystackWebhook($payload)->assertOk();

        $record = PaymentReconciliation::firstOrFail();
        $this->assertSame('superseded_reference_success', $record->reason);
        $this->assertSame('resolved_refund', $record->status);
        $this->assertSame('50000.00', (string) $record->amount);
        $refund = Refund::firstOrFail();
        $this->assertSame($refund->id, $record->refund_id);
        $this->assertSame('50000.00', (string) $refund->amount);
        $this->assertSame(Refund::STATUS_REQUESTED, $refund->status);

        $payment->refresh();
        $this->assertSame('80000.00', (string) $payment->amount);
        $this->assertSame('30000.00', (string) $payment->credited_amount);
        $this->assertSame('50000.00', (string) $payment->overpayment_amount);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        // Webhook replay dedupes: no second record/refund/amount bump.
        $this->postPaystackWebhook($payload)->assertOk();
        $this->assertSame(1, PaymentReconciliation::count());
        $this->assertSame(1, Refund::count());
        $this->assertSame('80000.00', (string) $payment->fresh()->amount);

        // Approving the excess refund returns the duplicate charge
        // without reopening the invoice.
        Http::fake(['api.paystack.co/refund' => Http::response(['status' => true, 'data' => [
            'id' => 910301, 'amount' => 5000000, 'status' => 'processed',
        ]], 200)]);
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refund->id}/approve")
            ->assertOk()->assertJsonPath('data.credited_amount', '0.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function capped_replay_superseded_success_flags_reconciliation_for_admin(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(50000);
        $payment = $this->makePendingPayment($user, $invoice, 30000);
        $oldReference = 'PAY-OLDCHECKOUT02';
        $payment->update(['previous_gateway_references' => [$oldReference]]);

        // Old 50k checkout settles while the capped 30k checkout is
        // still pending: mismatch, but recorded for resolution.
        $payload = ['event' => 'charge.success', 'data' => [
            'reference' => $oldReference, 'amount' => 5000000,
            'currency' => 'NGN', 'status' => 'success',
        ]];
        $this->postPaystackWebhook($payload)->assertOk();
        $this->postPaystackWebhook($payload)->assertOk(); // replay dedupes

        $this->assertSame('pending', $payment->fresh()->status);
        $record = PaymentReconciliation::firstOrFail();
        $this->assertSame(1, PaymentReconciliation::count());
        $this->assertSame('flagged', $record->status);
        $this->assertSame('superseded_reference_success', $record->reason);
        $this->assertSame('superseded_reference_success', $payment->fresh()->reconciliation_flag);

        // Capped checkout then settles; record stays flagged.
        $this->postPaystackWebhook(['event' => 'charge.success', 'data' => [
            'reference' => $payment->gateway_reference, 'amount' => 3000000,
            'currency' => 'NGN', 'status' => 'success',
        ]])->assertOk();
        $this->assertSame('successful', $payment->fresh()->status);
        $this->assertSame('flagged', $record->fresh()->status);

        // Admin refund resolution returns the duplicate 50k.
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'refund', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Duplicate superseded charge.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'resolved_refund')
            ->assertJsonPath('data.refund.amount', '50000.00');
        $payment->refresh();
        $this->assertSame('80000.00', (string) $payment->amount);
        $this->assertSame('30000.00', (string) $payment->credited_amount);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function foreign_currency_reconciliation_cannot_credit_or_refund_as_ngn(): void
    {
        $admin = $this->adminHeaders();
        $record = PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => 'PAY-USD-UNKNOWN1',
            'amount' => 100, 'currency' => 'USD', 'status' => 'flagged',
            'reason' => 'unknown_reference',
        ]);

        foreach (['credit', 'refund'] as $action) {
            $this->withHeaders($admin)
                ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                    'action' => $action, 'reason' => 'Trying anyway.',
                ])->assertStatus(422);
            $this->assertSame('flagged', $record->fresh()->status);
        }
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, Refund::count());

        // Dismissal with a reason (handled in the dashboard) works.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Refunded in USD via gateway dashboard.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk()->assertJsonPath('data.status', 'resolved_dismissed');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function system_idempotency_keys_cannot_be_planted(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);

        // Parent tries to plant the predictable overpayment key.
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => 'overpayment:' . $payment->id,
        ])->postJson('/api/v1/parent/refunds', [
            'payment_id' => $payment->id, 'amount' => 1000,
            'reason' => 'Planting a system key.',
        ])->assertStatus(422);
        $this->assertSame(0, Refund::count());

        // Defence in depth: even a directly-planted row under the
        // system key is never adopted by the automatic excess refund.
        [$user2, , , $invoice2] = $this->makeParentWithInvoice(50000);
        $overpaid = $this->makePendingPayment($user2, $invoice2, 80000);
        Refund::create([
            'payment_id' => $overpaid->id, 'invoice_id' => $invoice2->id,
            'requested_by' => $user2->id, 'amount' => 1000, 'currency' => 'NGN',
            'reason' => 'Planted.', 'status' => Refund::STATUS_REJECTED,
            'gateway' => 'paystack',
            'idempotency_key' => 'overpayment:' . $overpaid->id,
        ]);
        $this->postPaystackWebhook(['event' => 'charge.success', 'data' => [
            'reference' => $overpaid->gateway_reference, 'amount' => 8000000,
            'currency' => 'NGN', 'status' => 'success',
        ]])->assertOk();

        $excess = Refund::where('payment_id', $overpaid->id)
            ->where('amount', 30000)->first();
        $this->assertNotNull($excess, 'Automatic 30k excess refund must still be created.');
        $this->assertSame(Refund::STATUS_REQUESTED, $excess->status);
        $this->assertNotSame('overpayment:' . $overpaid->id, $excess->idempotency_key);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function no_id_refund_can_be_manually_confirmed_or_marked_failed_with_proof(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        // Gateway accepted, no refund id stored: nothing to poll.
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $admin = $this->adminHeaders();

        // Proof is mandatory.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
            ])->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($refundId)->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard refund 910401',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.resolution', 'manual_confirmed_processed');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'refund.manual_confirmed_processed']);

        // Mark-failed exit for another no-id in-flight refund.
        [, $token2, , , $payment2] = $this->makePaidPayment(50000);
        $refund2Id = $this->requestRefund($token2, $payment2->id, 20000);
        Refund::whereKey($refund2Id)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refund2Id}/resolve-mismatch", [
                'action' => 'mark_failed', 'proof_confirmed' => true,
                'proof_reference' => 'Gateway confirms no refund exists',
            ])->assertOk()->assertJsonPath('data.status', 'failed');
        // Cap released.
        $this->requestRefund($token2, $payment2->id, 50000);
    }

    // ------------------------------------------------------------------
    // 5. Backfill chronological netting (migration 000091)
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function backfill_nets_refunds_chronologically_and_repairs_invoices(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(50000, 50000, 'paid');

        // Legacy shape: P1 paid 50k, refunded in full, P2 repaid 50k.
        // 000090 credited P1 and left P2 as excess; refund credited
        // was uncapped. Invoice totals happen to look right.
        $p1 = $this->legacyPayment($user, $invoice, 50000, now()->subDays(3), credited: 50000);
        $refund = Refund::create([
            'payment_id' => $p1->id, 'invoice_id' => $invoice->id,
            'requested_by' => $user->id, 'amount' => 50000, 'currency' => 'NGN',
            'reason' => 'Legacy refund.', 'status' => Refund::STATUS_PROCESSED,
            'gateway' => 'paystack', 'processed_at' => now()->subDays(2),
            'credited_amount' => 60000, // uncapped legacy value
        ]);
        $p2 = $this->legacyPayment($user, $invoice, 50000, now()->subDay(), credited: 0);
        $p2->update(['overpayment_amount' => 50000, 'reconciliation_flag' => 'overpayment']);

        // Second invoice: refund reopened it, but paid_amount/status
        // were never repaired.
        [$user2, , , $invoice2] = $this->makeParentWithInvoice(50000, 50000, 'paid');
        $p3 = $this->legacyPayment($user2, $invoice2, 50000, now()->subDays(2), credited: 50000);
        $refund2 = Refund::create([
            'payment_id' => $p3->id, 'invoice_id' => $invoice2->id,
            'requested_by' => $user2->id, 'amount' => 20000, 'currency' => 'NGN',
            'reason' => 'Legacy partial refund.', 'status' => Refund::STATUS_PROCESSED,
            'gateway' => 'paystack', 'processed_at' => now()->subDay(),
            'credited_amount' => null,
        ]);

        // Parked-row confirmation backfill: processed response gains
        // the marker; a pending response does not.
        $parked = Refund::create([
            'payment_id' => $p2->id, 'invoice_id' => $invoice->id,
            'requested_by' => $user->id, 'amount' => 20000, 'currency' => 'NGN',
            'reason' => 'Legacy parked.', 'status' => Refund::STATUS_PROCESSING,
            'gateway' => 'paystack', 'gateway_amount' => 15000,
            'gateway_response' => ['id' => 910501, 'amount' => 1500000, 'status' => 'processed'],
        ]);
        $pending = Refund::create([
            'payment_id' => $p2->id, 'invoice_id' => $invoice->id,
            'requested_by' => $user->id, 'amount' => 10000, 'currency' => 'NGN',
            'reason' => 'Legacy pending.', 'status' => Refund::STATUS_PROCESSING,
            'gateway' => 'paystack', 'gateway_amount' => 9000,
            'gateway_response' => ['id' => 910502, 'amount' => 900000, 'status' => 'pending'],
        ]);

        $migration = require database_path('migrations/0001_01_01_000091_money_remediation_schema.php');
        $migration->up();
        $migration->up(); // idempotent re-run

        // Repay-after-refund: P2 credits the reopened invoice.
        $this->assertSame('50000.00', (string) $p1->fresh()->credited_amount);
        $this->assertSame('50000.00', (string) $p1->fresh()->refunded_amount);
        $this->assertSame('50000.00', (string) $refund->fresh()->credited_amount);
        $this->assertSame('50000.00', (string) $p2->fresh()->credited_amount);
        $this->assertSame('0.00', (string) $p2->fresh()->overpayment_amount);
        $this->assertNull($p2->fresh()->reconciliation_flag);
        $invoice->refresh();
        $this->assertSame('50000.00', (string) $invoice->paid_amount);
        $this->assertSame('paid', $invoice->status);

        // Reopened invoice repaired.
        $this->assertSame('20000.00', (string) $refund2->fresh()->credited_amount);
        $invoice2->refresh();
        $this->assertSame('30000.00', (string) $invoice2->paid_amount);
        $this->assertSame('partial', $invoice2->status);
        $this->assertNull($invoice2->paid_at);

        $this->assertNotNull($parked->fresh()->gateway_processed_confirmed_at);
        $this->assertTrue($parked->fresh()->isParkedMismatch());
        $this->assertNull($pending->fresh()->gateway_processed_confirmed_at);
        $this->assertFalse($pending->fresh()->isParkedMismatch());
        $this->assertTrue($pending->fresh()->isPendingMismatch());
    }

    // ------------------------------------------------------------------
    // 6. Stale-payment sweep rotation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function stale_payment_sweep_rotates_past_persistent_failures(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(1000000);
        $ids = [];
        for ($i = 1; $i <= 55; $i++) {
            $payment = Payment::create([
                'user_id' => $user->id, 'invoice_id' => $invoice->id,
                'amount' => 1000, 'currency' => 'NGN', 'gateway' => 'paystack',
                'gateway_reference' => 'PAY-STALE-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'status' => 'pending',
            ]);
            $ids[] = $payment->id;
        }
        Payment::whereIn('id', $ids)->update([
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]);

        // First 50 fail persistently at the gateway; the newer 5 succeed.
        Http::fake([
            'api.paystack.co/transaction/verify/*' => function ($request) {
                $reference = basename(parse_url($request->url(), PHP_URL_PATH));
                $number = (int) substr($reference, -3);
                if ($number <= 50) {
                    return Http::response(['status' => false, 'message' => 'Gateway error'], 500);
                }

                return Http::response(['status' => true, 'data' => [
                    'reference' => $reference, 'amount' => 100000,
                    'currency' => 'NGN', 'status' => 'success',
                ]], 200);
            },
        ]);

        $job = new RefreshStalePaymentsJob;
        $job->handle(app(\App\Features\Payments\Services\PaymentService::class));

        // Sweep 1 consumed the failing batch and advanced the cursor.
        $this->assertSame($ids[49], (int) Cache::get(RefreshStalePaymentsJob::CURSOR_KEY));
        $this->assertSame('pending', Payment::find($ids[54])->status);

        // Sweep 2 reaches the newer payments despite the failures.
        $job->handle(app(\App\Features\Payments\Services\PaymentService::class));
        foreach (array_slice($ids, 50) as $id) {
            $this->assertSame('successful', Payment::find($id)->status);
        }
        $this->assertSame('pending', Payment::find($ids[0])->status);
    }

    // ------------------------------------------------------------------
    // Helpers (mirroring MoneyFixRoundTest)
    // ------------------------------------------------------------------

    private function makeParentWithInvoice(float $amount, float $paidAmount = 0, string $status = 'pending'): array
    {
        $user = User::factory()->create(['role' => 'parent']);
        $parent = ParentModel::create(['user_id' => $user->id]);
        $student = Student::create([
            'admission_number' => 'ADM-' . strtoupper(Str::random(8)),
            'first_name' => 'Test',
            'last_name' => 'Child',
            'date_of_birth' => '2015-01-01',
            'gender' => 'female',
            'parent_id' => $parent->id,
            'status' => 'active',
        ]);
        $invoice = Invoice::create([
            'student_id' => $student->id,
            'amount' => $amount,
            'status' => $status,
            'generated_at' => now(),
            'paid_amount' => $paidAmount,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);

        return [$user, $this->createToken($user), $student, $invoice];
    }

    private function makePaidPayment(float $amount, ?float $credited = null, ?float $invoiceAmount = null): array
    {
        $invoiceAmount ??= $amount;
        [$user, $token, $student, $invoice] = $this->makeParentWithInvoice($invoiceAmount, $invoiceAmount, 'paid');
        $payment = Payment::create([
            'user_id' => $user->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'gateway_reference' => 'PAY-' . strtoupper(Str::random(10)),
            'status' => 'successful',
            'paid_at' => now(),
            'verified_at' => now(),
            'credited_amount' => $credited ?? $amount,
            'overpayment_amount' => $amount - ($credited ?? $amount),
        ]);
        $receipt = Receipt::create([
            'payment_id' => $payment->id,
            'receipt_number' => 'RCP-' . strtoupper(Str::random(10)),
            'amount' => $amount,
            'issued_at' => now(),
        ]);

        return [$user, $token, $student, $invoice, $payment, $receipt];
    }

    private function makePendingPayment(User $user, Invoice $invoice, float $amount): Payment
    {
        return Payment::create([
            'user_id' => $user->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'gateway_reference' => 'PAY-' . strtoupper(Str::random(10)),
            'status' => 'pending',
        ]);
    }

    private function legacyPayment(User $user, Invoice $invoice, float $amount, $paidAt, float $credited): Payment
    {
        return Payment::create([
            'user_id' => $user->id, 'invoice_id' => $invoice->id,
            'amount' => $amount, 'currency' => 'NGN', 'gateway' => 'paystack',
            'gateway_reference' => 'PAY-' . strtoupper(Str::random(10)),
            'status' => 'successful', 'paid_at' => $paidAt,
            'credited_amount' => $credited,
            'overpayment_amount' => $amount - $credited,
        ]);
    }

    private function requestRefund(string $token, int $paymentId, ?float $amount): int
    {
        $payload = ['payment_id' => $paymentId, 'reason' => 'Refund requested by parent.'];
        if ($amount !== null) {
            $payload['amount'] = $amount;
        }

        return $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', $payload)
            ->assertCreated()
            ->json('data.id');
    }

    private function adminHeaders(string $role = 'finance_officer'): array
    {
        $admin = User::factory()->create(['role' => $role]);

        return ['Authorization' => 'Bearer ' . $this->createToken($admin)];
    }

    private function postPaystackWebhook(array $payload)
    {
        $raw = json_encode($payload);
        $signature = hash_hmac('sha512', $raw, (string) config('services.paystack.secret_key'));

        return $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
        ], $raw);
    }

    private function createToken(User $user): string
    {
        $token = Str::random(64);
        Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(480),
        ]);

        return $token;
    }
}

<?php

namespace Tests\Feature;

use App\Features\Payments\Services\GatewayRefundLedger;
use App\Features\Payments\Services\PaymentException;
use App\Features\Payments\Services\PaymentService;
use App\Features\Payments\Services\RefundService;
use App\Models\GatewayRefundEntry;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ownership / no-id identity / dismissal-replay / concurrency
 * regressions. Gateway traffic is Http::fake'd or signed webhooks.
 */
class OwnershipIdentityConcurrencyTest extends TestCase
{
    private function settleRefund(int $paymentAmount, int $refundAmount, int $entryId): array
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment($paymentAmount);
        $refundId = $this->requestRefund($token, $payment->id, $refundAmount);
        $admin = $this->adminHeaders();
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => $entryId, 'amount' => $refundAmount * 100, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');

        return [$token, $invoice, $payment, $refundId, $admin];
    }

    private function webhook(?int $refundId, Payment $payment, ?int $entryId, int $amount, string $status, array $extra = []): void
    {
        $data = array_merge([
            'amount' => $amount * 100, 'status' => $status,
            'transaction' => ['reference' => $payment->gateway_reference],
        ], $extra);
        if ($entryId !== null) {
            $data['id'] = $entryId;
        }
        if ($refundId !== null) {
            $data['merchant_note'] = 'Refund #' . $refundId . ': parent request';
        }
        $this->postPaystackWebhook(['event' => 'refund.' . $status, 'data' => $data])
            ->assertOk();
    }

    private function processingRefund(Payment $payment, string $token, int $amount, string $reference): int
    {
        $refundId = $this->requestRefund($token, $payment->id, $amount);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => $reference,
        ]);

        return $refundId;
    }

    private function fakeRefreshList(array $items): void
    {
        Http::fake(function ($request) use ($items) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? $items : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
    }

    // P1-1: foreign entry in another payment's refresh list never mutates.
    #[\PHPUnit\Framework\Attributes\Test]
    public function foreign_unmatched_refresh_never_mutates_owner_entry(): void
    {
        [$tokenA, , $paymentA, $refundA, $admin] = $this->settleRefund(50000, 20000, 970001);
        [, $tokenB, , , $paymentB] = $this->makePaidPayment(50000);
        $refundB = $this->processingRefund($paymentB, $tokenB, 10000, '970102');
        Refund::whereKey($refundB)->update(['gateway_refund_reference' => null]);

        $this->fakeRefreshList([
            ['id' => 970102, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundB . ': parent request'],
            // Foreign: payment A's settled entry, inflated amount.
            ['id' => 970001, 'amount' => 3500000, 'status' => 'processed'],
        ]);
        // Blocker surfaces as gateway_error (502) with refund state.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundB}/refresh")
            ->assertStatus(502);

        $entryA = GatewayRefundEntry::where('gateway_entry_id', '970001')->firstOrFail();
        $this->assertSame('20000.00', (string) $entryA->amount);
        $this->assertSame('20000.00', (string) $entryA->accounted_amount);
        $this->assertSame($paymentA->id, (int) $entryA->payment_id);
        $this->assertSame($refundA, (int) $entryA->refund_id);
        $this->assertSame(2000000, Refund::find($refundA)->effectiveReservedKobo());

        $conflict = PaymentReconciliation::where('payment_id', $paymentB->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->assertStringContainsString(':conflict:', $conflict->gateway_reference);

        // Dismiss exit on B; A untouched and fully usable.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Foreign entry reference in list.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk()->assertJsonPath('data.status', 'resolved_dismissed');
        $this->assertSame('20000.00', (string) $entryA->fresh()->amount);
        $this->requestRefund($tokenA, $paymentA->id, 30000);
    }

    // P1-1 stranded variant: dismissed unmatched entry on A, foreign
    // signal via B must not strand A blocked with no exit.
    #[\PHPUnit\Framework\Attributes\Test]
    public function foreign_signal_does_not_strand_dismissed_unmatched_owner(): void
    {
        [, $tokenA, , , $paymentA] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $paymentA, 970201, 20000, 'processed');
        $recordA = PaymentReconciliation::where('payment_id', $paymentA->id)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$recordA->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Proven not paid out.',
                'expected_amount' => (float) $recordA->fresh()->amount,
            ])->assertOk();

        [, $tokenB, , , $paymentB] = $this->makePaidPayment(50000);
        $refundB = $this->processingRefund($paymentB, $tokenB, 10000, '970202');
        Refund::whereKey($refundB)->update(['gateway_refund_reference' => null]);
        $this->fakeRefreshList([
            ['id' => 970202, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundB . ': parent request'],
            ['id' => 970201, 'amount' => 3500000, 'status' => 'processed'],
        ]);
        // Blocker surfaces as gateway_error (502) with refund state.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundB}/refresh")
            ->assertStatus(502);

        $entryA = GatewayRefundEntry::where('gateway_entry_id', '970201')->firstOrFail();
        $this->assertSame('20000.00', (string) $entryA->amount);
        $this->assertSame('dismissed', $entryA->resolution);
        $this->assertSame($paymentA->id, (int) $recordA->fresh()->payment_id);
        $this->assertSame('resolved_dismissed', $recordA->fresh()->status);

        $conflict = PaymentReconciliation::where('payment_id', $paymentB->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Foreign entry reference.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk();
        // A is not stranded: full balance refundable again.
        $this->requestRefund($tokenA, $paymentA->id, 50000);
    }

    // P1-1: cross-payment webhook (transaction B, entry/note A).
    #[\PHPUnit\Framework\Attributes\Test]
    public function cross_payment_webhook_flags_conflict_without_mutating_owner(): void
    {
        [$tokenA, , $paymentA, $refundA, $admin] = $this->settleRefund(50000, 20000, 970301);
        [, , , , $paymentB] = $this->makePaidPayment(50000);

        $this->webhook($refundA, $paymentB, 970301, 35000, 'processed');

        $entryA = GatewayRefundEntry::where('gateway_entry_id', '970301')->firstOrFail();
        $this->assertSame('20000.00', (string) $entryA->amount);
        $this->assertSame('20000.00', (string) $entryA->accounted_amount);
        $conflict = PaymentReconciliation::where('payment_id', $paymentB->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->assertStringContainsString(':conflict:', $conflict->gateway_reference);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Cross-payment signal anomaly.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk();
        $this->requestRefund($tokenA, $paymentA->id, 30000);
    }

    // P1-2: no-id correction with stable flw_ref merges, accounts once.
    #[\PHPUnit\Framework\Attributes\Test]
    public function no_id_flw_ref_correction_merges_and_accounts_once(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'pending', ['flw_ref' => 'FLW-REF-1']);
        $this->webhook(null, $payment, null, 15000, 'processed', ['flw_ref' => 'FLW-REF-1']);

        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('15000.00', (string) $entry->amount);
        $this->assertSame('processed', $entry->status);
        $records = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->get();
        $this->assertCount(1, $records);
        $this->assertSame('15000.00', (string) $records[0]->amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$records[0]->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($records[0]->id)->value('amount'),
            ])->assertOk()->assertJsonPath('data.status', 'resolved_adjusted');
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $this->requestRefund($token, $payment->id, 35000);
    }

    // P1-2: truly anonymous pending -> processed correction merges.
    #[\PHPUnit\Framework\Attributes\Test]
    public function anonymous_no_id_pending_to_processed_merges(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'pending');
        $this->webhook(null, $payment, null, 15000, 'processed');

        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $record = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->assertSame('15000.00', (string) $record->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-2: distinct duplicates distinguished by stable ref stay split.
    #[\PHPUnit\Framework\Attributes\Test]
    public function no_id_distinct_stable_refs_do_not_merge(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'processed', ['flw_ref' => 'FLW-A']);
        $this->webhook(null, $payment, null, 15000, 'processed', ['flw_ref' => 'FLW-B']);

        $this->assertSame(2, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $records = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->orderBy('id')->get();
        $this->assertCount(2, $records);
        foreach ($records as $record) {
            $this->withHeaders($admin)
                ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                    'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
                ])->assertOk();
        }
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P1-2: pending duplicate on top of processed anonymous entry is
    // distinct, reserved/flagged, with a dismiss exit.
    #[\PHPUnit\Framework\Attributes\Test]
    public function anonymous_pending_duplicate_on_processed_stays_distinct(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'processed');
        $this->webhook(null, $payment, null, 5000, 'pending');

        $this->assertSame(2, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $records = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->orderBy('id')->get();
        $this->assertCount(2, $records);
        $processed = $records->firstWhere('amount', '10000.00');
        $pending = $records->firstWhere('amount', '5000.00');
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$processed->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($processed->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('40000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('flagged', $pending->fresh()->status);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$pending->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Pending duplicate cancelled.',
                'expected_amount' => (float) $pending->fresh()->amount,
            ])->assertOk();
    }

    // P1-2: unknown-payment no-id correction, then known payment.
    #[\PHPUnit\Framework\Attributes\Test]
    public function unknown_payment_no_id_correction_then_known_merges(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $unknown = new Payment(['gateway_reference' => 'PAY-UNKNOWN-NOID']);
        $this->webhook(null, $unknown, null, 10000, 'pending', ['flw_ref' => 'FLW-U1']);
        $this->webhook(null, $unknown, null, 15000, 'processed', ['flw_ref' => 'FLW-U1']);
        $records = PaymentReconciliation::whereNull('payment_id')
            ->where('status', 'flagged')->get();
        $this->assertCount(1, $records);
        $this->assertSame('15000.00', (string) $records[0]->amount);

        // Payment becomes known (same flw_ref): one entry/record.
        $this->webhook(null, $payment, null, 15000, 'processed', ['flw_ref' => 'FLW-U1']);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $record = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->assertSame('15000.00', (string) $record->amount);
        $this->assertSame(0, PaymentReconciliation::whereNull('payment_id')
            ->where('status', 'flagged')->count());
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-2: Flutterwave no-id webhook correction merges by flw_ref.
    #[\PHPUnit\Framework\Attributes\Test]
    public function flutterwave_no_id_correction_merges(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $payment->update(['gateway' => 'flutterwave']);
        $admin = $this->adminHeaders();
        $service = app(RefundService::class);
        $service->handleFlutterwaveRefundWebhook('refund.completed', [
            'tx_ref' => $payment->gateway_reference, 'flw_ref' => 'FLW-F1',
            'amount_refunded' => 10000, 'status' => 'pending',
        ]);
        $service->handleFlutterwaveRefundWebhook('refund.completed', [
            'tx_ref' => $payment->gateway_reference, 'flw_ref' => 'FLW-F1',
            'amount_refunded' => 15000, 'status' => 'completed',
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $record = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->assertSame('15000.00', (string) $record->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-3: identical pending replay never resurrects marked-failed.
    #[\PHPUnit\Framework\Attributes\Test]
    public function identical_pending_replay_never_resurrects_marked_failed(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 20000, '970401');
        $this->webhook($refundId, $payment, 970401, 25000, 'processed');
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed', 'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard: no payout',
            ])->assertOk()->assertJsonPath('data.status', 'failed');

        $this->webhook($refundId, $payment, 970401, 25000, 'pending');
        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_FAILED, $refund->status);
        $this->assertSame('marked_failed_with_proof', $refund->resolution);
        $this->assertSame(0, $refund->effectiveReservedKobo());
        $this->assertSame(0, PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->count());

        // Genuine amount change flags (refund stays failed/provenance).
        $this->webhook($refundId, $payment, 970401, 30000, 'pending');
        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_FAILED, $refund->status);
        $this->assertSame('marked_failed_with_proof', $refund->resolution);
        $record = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->firstOrFail();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 1000,
                'reason' => 'Blocked by flagged revival.',
            ])->assertStatus(422);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Pending signal was reporting error.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();
        $this->requestRefund($token, $payment->id, 50000);
    }

    // P1-3 pending-entry variant.
    #[\PHPUnit\Framework\Attributes\Test]
    public function identical_pending_replay_of_pending_entry_stays_failed(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 20000, '970402');
        $this->webhook($refundId, $payment, 970402, 20000, 'pending');
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed', 'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard: cancelled',
            ])->assertOk()->assertJsonPath('data.status', 'failed');

        $this->webhook($refundId, $payment, 970402, 20000, 'pending');
        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_FAILED, $refund->status);
        $this->assertSame('marked_failed_with_proof', $refund->resolution);
        $this->assertSame(0, PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->count());
        $this->requestRefund($token, $payment->id, 50000);
    }

    // P1-4 interleaving: stale dismiss snapshot cannot silently
    // dismiss a processed/pending duplicate at its new amount.
    #[\PHPUnit\Framework\Attributes\Test]
    public function stale_dismiss_snapshot_aborts_and_reflags(): void
    {
        [, , $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 970501);
        $this->webhook($refundId, $payment, 970502, 10000, 'pending');
        $stale = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        // Racing amount change updates entry + record.
        $this->webhook($refundId, $payment, 970502, 40000, 'pending');

        $adminUser = User::factory()->create(['role' => 'finance_officer']);
        try {
            app(PaymentService::class)->resolveReconciliation(
                $adminUser, $stale, 'dismiss', 'Duplicate cancelled.',
                null, 1000000, // expected_amount reviewed at 10000
            );
            $this->fail('Stale dismiss should abort with 409.');
        } catch (PaymentException $e) {
            $this->assertSame(409, $e->status);
        }
        $record = $stale->fresh();
        $this->assertSame('flagged', $record->status);
        $this->assertSame('40000.00', (string) $record->amount);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '970502')->firstOrFail();
        $this->assertNull($entry->resolution);

        // Fresh dismiss knowingly succeeds.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => '40k duplicate cancelled.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();
        $this->assertSame('dismissed', $entry->fresh()->resolution);
    }

    // P1-4 interleaving: stale adjust snapshot aborts, fresh adjust
    // accounts the corrected truth exactly once.
    #[\PHPUnit\Framework\Attributes\Test]
    public function stale_adjust_snapshot_aborts_then_accounts_once(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, 970601, 10000, 'processed');
        $stale = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->webhook(null, $payment, 970601, 15000, 'processed');

        $adminUser = User::factory()->create(['role' => 'finance_officer']);
        try {
            app(RefundService::class)->adjustRefundReconciliation($adminUser, $stale);
            $this->fail('Stale adjust should abort with 409.');
        } catch (PaymentException $e) {
            $this->assertSame(409, $e->status);
        }
        $record = $stale->fresh();
        $this->assertSame('flagged', $record->status);
        $this->assertSame('15000.00', (string) $record->amount);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertStatus(409);
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-4 interleaving: stale accept snapshot aborts; fresh accept
    // settles the corrected total once.
    #[\PHPUnit\Framework\Attributes\Test]
    public function stale_accept_snapshot_aborts_then_settles_once(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 20000, '970701');
        $this->webhook($refundId, $payment, 970701, 25000, 'processed');
        $stale = Refund::find($refundId);
        $this->webhook($refundId, $payment, 970701, 30000, 'processed');

        $adminUser = User::factory()->create(['role' => 'finance_officer']);
        try {
            app(RefundService::class)->resolveMismatch(
                $adminUser, $stale, 'accept_gateway_amount',
            );
            $this->fail('Stale accept should abort with 409.');
        } catch (PaymentException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '30000.00');
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-4: manual-confirm duplicate exactly once; parallel second
    // confirm/accept cannot double-decrement the invoice.
    #[\PHPUnit\Framework\Attributes\Test]
    public function manual_confirm_duplicate_exactly_once(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $admin = $this->adminHeaders();
        $this->webhook($refundId, $payment, 970801, 10000, 'pending');
        Refund::whereKey($refundId)->update(['gateway_refund_reference' => null]);
        $this->webhook($refundId, $payment, 970802, 10000, 'processed');

        $payload = [
            'action' => 'manual_confirm_processed', 'proof_confirmed' => true,
            'proof_reference' => 'Gateway dashboard original refund',
        ];
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", $payload)
            ->assertOk()->assertJsonPath('data.amount', '20000.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", $payload)
            ->assertStatus(409);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertStatus(409);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P2: parked + processed duplicate settle-original-only path.
    #[\PHPUnit\Framework\Attributes\Test]
    public function accept_original_only_leaves_duplicate_flagged_then_accepts(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 20000, '970901');
        $this->webhook($refundId, $payment, 970901, 25000, 'processed');
        $this->webhook($refundId, $payment, 970902, 10000, 'processed');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_original_only',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '25000.00');
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $duplicate = GatewayRefundEntry::where('gateway_entry_id', '970902')->firstOrFail();
        $this->assertSame('0.00', (string) $duplicate->accounted_amount);
        $record = PaymentReconciliation::where('gateway_reference', '970902')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);

        // Duplicate exit: accept the remaining gateway total.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '35000.00');
        $this->assertSame('15000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('10000.00', (string) $duplicate->fresh()->accounted_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);
    }

    // P1-4 unit: deadlock/serialization/unique classification.
    #[\PHPUnit\Framework\Attributes\Test]
    public function concurrency_error_classification(): void
    {
        foreach (['40P01', '40001', '23505'] as $state) {
            $pdo = new \PDOException('concurrency');
            $pdo->errorInfo = [$state, 0, 'concurrency'];
            $e = new QueryException('pgsql', 'select 1', [], $pdo);
            $this->assertTrue(
                GatewayRefundLedger::isRetryableConcurrencyError($e),
                "SQLSTATE {$state} must be retryable",
            );
        }
        $pdo = new \PDOException('deadlock detected');
        $pdo->errorInfo = ['40P01', 0, 'deadlock detected'];
        $this->assertTrue(GatewayRefundLedger::isRetryableConcurrencyError(
            new QueryException('pgsql', 'select 1', [], $pdo),
        ));
        $pdo = new \PDOException('syntax error');
        $pdo->errorInfo = ['42601', 0, 'syntax error'];
        $this->assertFalse(GatewayRefundLedger::isRetryableConcurrencyError(
            new QueryException('pgsql', 'select 1', [], $pdo),
        ));
    }

    // Helpers -----------------------------------------------------------
    private function makePaidPayment(float $amount): array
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
            'status' => 'paid',
            'generated_at' => now(),
            'paid_amount' => $amount,
            'paid_at' => now(),
        ]);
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
            'credited_amount' => $amount,
            'overpayment_amount' => 0,
        ]);
        $receipt = Receipt::create([
            'payment_id' => $payment->id,
            'receipt_number' => 'RCP-' . strtoupper(Str::random(10)),
            'amount' => $amount,
            'issued_at' => now(),
        ]);

        return [$user, $this->createToken($user), $student, $invoice, $payment, $receipt];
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

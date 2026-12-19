<?php

namespace Tests\Feature;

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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Evidence-variance / zero-correction / one-pass absence regressions:
 *  1. created_at parsed to an instant; retained identity evidence
 *     matches an adjusted no-id entry when evidence appears, changes
 *     (with any retained overlap) or disappears across replays;
 *  2. no-id -> gateway-id and manual -> gateway transitions are
 *     possible duplicates with delta/merge (and explicit distinct)
 *     exits, never a full-amount adjust that double-accounts;
 *  3. correction to zero reverses accounting truthfully (invoice,
 *     credited amount, receipt void state), correction beyond the
 *     payment flags the excess receivable;
 *  4. genuinely stale absence closure completes in ONE refresh;
 *  5. pending unmatched adjust clarity + expected-amount review CAS.
 * Gateways are Http::fake'd / signed webhooks only.
 */
class EvidenceVarianceZeroCorrectionTest extends TestCase
{
    private function settleRefund(int $paymentAmount, int $refundAmount, int $entryId): array
    {
        [, $token, , $invoice, $payment, $receipt] = $this->makePaidPayment($paymentAmount);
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

        return [$token, $invoice, $payment, $refundId, $admin, $receipt];
    }

    private function manualSettle(int $paymentAmount, int $refundAmount): array
    {
        [, $token, , $invoice, $payment, $receipt] = $this->makePaidPayment($paymentAmount);
        $admin = $this->adminHeaders();
        $refundId = $this->requestRefund($token, $payment->id, $refundAmount);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'DASH-MANUAL-1',
            ])->assertOk()->assertJsonPath('data.status', 'processed');

        return [$token, $invoice, $payment, $refundId, $admin, $receipt];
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

    private function flagged(Payment $payment)
    {
        return PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->orderBy('id')->get();
    }

    private function adjustRecord(array $admin, int $recordId, array $extra = [])
    {
        return $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$recordId}/resolve",
                array_merge(['action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($recordId)->value('amount')], $extra));
    }

    // 1a: same instant, different created_at format, after adjustment.
    #[\PHPUnit\Framework\Attributes\Test]
    public function created_at_instant_reformat_matches_adjusted_entry(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00.000Z',
        ]);
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        // Same instant reformatted (offset form), same note: one entry.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19 12:00:00+02:00',
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Epoch form of the same instant also matches.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => strtotime('2026-12-19T10:00:00Z'),
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
    }

    // 1b: evidence changes (stamp moves, stable ref disappears) and
    // retained note text overlaps: a single overlap no longer
    // overrides the differing stamp, so this flags as a possible
    // duplicate whose adjust is still delta-only.
    #[\PHPUnit\Framework\Attributes\Test]
    public function evidence_change_with_retained_overlap_delta_only(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-EV-1',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();

        $this->webhook(null, $payment, null, 20000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-20T09:30:00Z',
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($delta->payload['possible_duplicate'] ?? false));
        $this->assertSame('5000.00', (string) ($delta->payload['delta_amount'] ?? ''));
        $this->adjustRecord($admin, $delta->id)->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 1c: retained evidence set survives payload overwrite: a stamp
    // seen before an intermediate replay still identifies the entry.
    #[\PHPUnit\Framework\Attributes\Test]
    public function retained_evidence_set_survives_payload_overwrite(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-EV-2', 'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();

        // Intermediate replay: stable ref matches, stamp changes.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-EV-2', 'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($payment));

        // Later replay carries only the FIRST stamp, no stable ref.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertNotEmpty($entry->identity_evidence);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 1d: evidence appearing after adjustment, and disappearing.
    #[\PHPUnit\Framework\Attributes\Test]
    public function evidence_appearing_and_disappearing_matches_adjusted(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed');
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-EV-3',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));

        $this->webhook(null, $payment, null, 15000, 'processed');
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
    }

    // 2a: no-id adjusted entry, replay now carries a gateway id:
    // possible duplicate, adjust accounts only the delta (zero).
    #[\PHPUnit\Framework\Attributes\Test]
    public function no_id_to_gateway_id_possible_duplicate_delta_exit(): void
    {
        [$token, $invoice, $payment] = [null, null, null];
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed');
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        $this->webhook(null, $payment, 991001, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('0.00', (string) ($record->payload['delta_amount'] ?? ''));
        $this->assertSame('15000.00', (string) ($record->payload['accounted_amount'] ?? ''));

        // Adjust = delta-only merge: accounting does not move.
        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('991001', (string) $entry->gateway_entry_id);
        $this->assertSame('15000.00', (string) $entry->accounted_amount);

        // Replay by id is a no-op; remaining balance refundable.
        $this->webhook(null, $payment, 991001, 15000, 'processed');
        $this->assertCount(0, $this->flagged($payment));
        $this->requestRefund($token, $payment->id, 35000);
    }

    // 2b: no-id -> id with a larger amount: delta adjust accounts 5k.
    #[\PHPUnit\Framework\Attributes\Test]
    public function no_id_to_gateway_id_delta_amount_adjusts_delta_only(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed');
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();

        $this->webhook(null, $payment, 991002, 20000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('5000.00', (string) ($record->payload['delta_amount'] ?? ''));

        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('991002', (string) $entry->gateway_entry_id);
        $this->assertSame('20000.00', (string) $entry->amount);
        $this->assertSame('20000.00', (string) $entry->accounted_amount);
    }

    // 2c: admin who proves the id signal is distinct money can still
    // account it in full, explicitly.
    #[\PHPUnit\Framework\Attributes\Test]
    public function possible_duplicate_distinct_exit_accounts_full(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed');
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();

        $this->webhook(null, $payment, 991003, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust_distinct', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
                'reason' => 'Gateway dashboard shows two separate refunds.',
            ])->assertOk();
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('30000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 2d: manual confirmation, then the gateway signal arrives with
    // an id naming the refund: possible duplicate, never double.
    #[\PHPUnit\Framework\Attributes\Test]
    public function manual_to_gateway_possible_duplicate_merge_exit(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        $this->webhook($refundId, $payment, 991004, 20000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        // Dismiss = merge (same money), with a reason.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Same refund as the manual confirmation.',
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('991004', (string) $entry->gateway_entry_id);
        $this->assertSame('20000.00', (string) $entry->accounted_amount);

        $this->webhook($refundId, $payment, 991004, 20000, 'processed');
        $this->assertCount(0, $this->flagged($payment));
    }

    // 2e: unstamped/no-note replay matches a manually settled entry;
    // a different amount is a delta correction on its owner.
    #[\PHPUnit\Framework\Attributes\Test]
    public function unstamped_replay_matches_manual_entry_then_delta(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);

        $this->webhook(null, $payment, null, 20000, 'processed');
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));

        $this->webhook(null, $payment, null, 25000, 'processed');
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertSame('5000.00', (string) $delta->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk();
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 3a: settled 20k corrected to zero: accept reverses accounting.
    #[\PHPUnit\Framework\Attributes\Test]
    public function zero_correction_accept_reverses_accounting(): void
    {
        [$token, $invoice, $payment, $refundId, $admin, $receipt] =
            $this->settleRefund(50000, 20000, 991101);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        $this->webhook($refundId, $payment, 991101, 0, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertSame('-20000.00', (string) $record->amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '0.00');

        $refund = Refund::find($refundId);
        $this->assertSame('0.00', (string) $refund->credited_amount);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('0.00', (string) $payment->fresh()->refunded_amount);
        $this->assertNull($receipt->fresh()->voided_at);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '991101')->firstOrFail();
        $this->assertSame('0.00', (string) $entry->amount);
        $this->assertSame('0.00', (string) $entry->accounted_amount);
        $this->assertCount(0, $this->flagged($payment));
        $this->requestRefund($token, $payment->id, 50000);
    }

    // 3b: full refund corrected to zero via record adjust unvoids.
    #[\PHPUnit\Framework\Attributes\Test]
    public function zero_correction_adjust_unvoids_receipt(): void
    {
        [, $invoice, $payment, $refundId, $admin, $receipt] =
            $this->settleRefund(50000, 50000, 991102);
        $this->assertNotNull($receipt->fresh()->voided_at);
        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);

        $this->webhook($refundId, $payment, 991102, 0, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->adjustRecord($admin, $record->id)->assertOk();

        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('0.00', (string) $payment->fresh()->refunded_amount);
        $this->assertNull($receipt->fresh()->voided_at);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 3c: parked mismatch at gateway zero accepts to zero accounting.
    #[\PHPUnit\Framework\Attributes\Test]
    public function parked_zero_gateway_amount_accepts(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => '991103',
        ]);
        $this->webhook($refundId, $payment, 991103, 0, 'processed');
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '0.00');
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('0.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
        $this->requestRefund($token, $payment->id, 50000);
    }

    // 3d: correction beyond the payment flags the excess receivable.
    #[\PHPUnit\Framework\Attributes\Test]
    public function correction_beyond_payment_flags_excess_receivable(): void
    {
        [, $invoice, $payment, $refundId, $admin, $receipt] =
            $this->settleRefund(50000, 20000, 991104);
        $this->webhook($refundId, $payment, 991104, 60000, 'processed');
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk();

        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('60000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertNotNull($receipt->fresh()->voided_at);
        $excess = $this->flagged($payment)->firstOrFail();
        $this->assertSame('refund_excess_receivable', $excess->reason);
        $this->assertSame('10000.00', (string) $excess->amount);

        // Credit/adjust are not truthful exits for a receivable.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$excess->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($excess->id)->value('amount'),
            ])->assertStatus(422);
        $this->adjustRecord($admin, $excess->id)->assertStatus(422);
        $this->assertCount(1, $this->flagged($payment));

        // Dismiss with a reason (recovered / written off) closes it.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$excess->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $excess->fresh()->amount,
                'reason' => 'Excess recovered from the gateway.',
            ])->assertOk();
        $this->assertCount(0, $this->flagged($payment));
    }

    // 4: genuinely stale entry + record + stale claim resolve in
    // ONE refresh (the sweep's own mutation must not trip its guard).
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_stale_entry_record_claim_one_pass(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
            'claim_token' => 'stale-claim-token',
            'claim_claimed_at' => now()->subMinutes(30),
        ]);
        GatewayRefundEntry::create([
            'refund_id' => $refundId, 'payment_id' => $payment->id,
            'gateway' => 'paystack', 'gateway_entry_id' => '991201',
            'merchant_note_refund_id' => $refundId,
            'kind' => GatewayRefundEntry::KIND_DUPLICATE,
            'status' => GatewayRefundEntry::STATUS_PENDING,
            'amount' => '10000.00', 'max_pending_amount' => '10000.00',
            'accounted_amount' => '0.00', 'source' => 'webhook',
            'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subHour(),
        ]);
        PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '991201',
            'reason' => 'duplicate_gateway_refund',
            'payment_id' => $payment->id, 'refund_id' => $refundId,
            'amount' => '10000.00', 'currency' => 'NGN', 'status' => 'flagged',
            'payload' => ['gateway_status' => 'pending',
                'gateway_refund_id' => '991201'],
        ]);

        Http::fake(function ($request) {
            return Http::response(['status' => true, 'data' => [],
                'meta' => ['pageCount' => 1]], 200);
        });
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertOk();

        $entry = GatewayRefundEntry::where('gateway_entry_id', '991201')->firstOrFail();
        $this->assertSame('failed', $entry->status);
        $this->assertSame('dismissed', $entry->resolution);
        $this->assertCount(0, $this->flagged($payment));
        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_APPROVED, $refund->status);
        $this->assertNull($refund->claim_token);
    }

    // 5a: pending unmatched adjust says wait-for-processed, then the
    // landing makes adjust work.
    #[\PHPUnit\Framework\Attributes\Test]
    public function pending_unmatched_adjust_clarity(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'pending', [
            'flw_ref' => 'FLW-PEND-1',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $response = $this->adjustRecord($admin, $record->id)->assertStatus(422);
        $this->assertStringContainsStringIgnoringCase(
            'pending', (string) $response->json('message'));
        $this->assertStringContainsStringIgnoringCase(
            'processed', (string) $response->json('message'));
        $this->assertCount(1, $this->flagged($payment));

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PEND-1',
        ]);
        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // 5b: expected_amount CAS — a correction after the admin viewed
    // the record aborts adjust with 409, accounting untouched.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjust_expected_amount_review_guard(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, 991301, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();

        // Correction lands after the admin loaded the 15000 record.
        $this->webhook(null, $payment, 991301, 20000, 'processed');
        $this->adjustRecord($admin, $record->id, ['expected_amount' => 15000])
            ->assertStatus(409);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $record->fresh()->amount);
        $this->assertCount(1, $this->flagged($payment));

        $this->adjustRecord($admin, $record->id, ['expected_amount' => 20000])
            ->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 5c: expected_gateway_amount CAS on accept.
    #[\PHPUnit\Framework\Attributes\Test]
    public function accept_expected_gateway_amount_review_guard(): void
    {
        [, $invoice, $payment, $refundId, $admin] =
            $this->settleRefund(50000, 20000, 991302);
        $this->webhook($refundId, $payment, 991302, 25000, 'processed');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
                'expected_gateway_amount' => 22000,
            ])->assertStatus(409);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertCount(1, $this->flagged($payment));

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
                'expected_gateway_amount' => 25000,
            ])->assertOk();
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 2f: evidence ALL changed (no retained overlap) after
    // adjustment: possible duplicate, never a second full adjust.
    #[\PHPUnit\Framework\Attributes\Test]
    public function evidence_all_changed_possible_duplicate(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->adjustRecord($admin, $this->flagged($payment)->firstOrFail()->id)->assertOk();

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-21T10:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());

        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));

        // Replay with the new evidence now matches retained identity.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-21T10:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
    }

    // 2g: pending possible duplicate: adjust/distinct wait for
    // processed, merge exit available immediately.
    #[\PHPUnit\Framework\Attributes\Test]
    public function pending_possible_duplicate_exits(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->webhook($refundId, $payment, 991005, 20000, 'pending');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));

        $response = $this->adjustRecord($admin, $record->id)->assertStatus(422);
        $this->assertStringContainsStringIgnoringCase(
            'pending', (string) $response->json('message'));
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust_distinct', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Distinct pending refund.',
            ])->assertStatus(422);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Same refund as the manual confirmation.',
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertCount(0, $this->flagged($payment));

        // Landing processed under the adopted id is a replay.
        $this->webhook($refundId, $payment, 991005, 20000, 'processed');
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 3e: excess receivable auto-closes when a later correction
    // brings the total back within the payment.
    #[\PHPUnit\Framework\Attributes\Test]
    public function excess_receivable_closes_when_total_back_within_payment(): void
    {
        [, $invoice, $payment, $refundId, $admin] =
            $this->settleRefund(50000, 20000, 991105);
        $this->webhook($refundId, $payment, 991105, 60000, 'processed');
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk();
        $this->assertSame('refund_excess_receivable',
            $this->flagged($payment)->firstOrFail()->reason);

        $this->webhook($refundId, $payment, 991105, 40000, 'processed');
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk();
        $this->assertSame('10000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('40000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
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

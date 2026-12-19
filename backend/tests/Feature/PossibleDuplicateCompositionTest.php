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
 * Possible-duplicate composition regressions (DEPLOYMENT.md §7
 * pre-enablement backlog):
 *  1. absence sweep never auto-dismisses a possible-duplicate flag
 *     (own or sibling refresh, id present processed or absent);
 *  2. a single retained-evidence overlap (same instant / generic
 *     note / date-only stamp) never silently merges distinct money
 *     or overrides a differing stable ref / note — it flags a
 *     possible duplicate with delta/merge/distinct exits;
 *  3. adjust_distinct entries carry a synthetic no-id identity +
 *     retained signal evidence, are visible to weak-identity
 *     search, suspect selection prefers evidence overlap over
 *     exact amount, and a later gateway id flags the correct
 *     entry with a delta exit;
 *  4. possible-duplicate -> failed reconciles the record (pending
 *     closes truthfully, processed stays flagged with unpoisoned
 *     exits, a later processed signal re-flags the single record);
 *  P2 id -> no-id is symmetric (possible-duplicate delta/merge
 *     presentation) and expected_amount is required server-side
 *     for merge/dismiss.
 * Gateways are Http::fake'd / signed webhooks only; no real money.
 */
class PossibleDuplicateCompositionTest extends TestCase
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

    /** Adjust a no-id unmatched signal into accounting; returns entry. */
    private function adjustNoId(Payment $payment, array $admin, int $amount, array $extra = []): GatewayRefundEntry
    {
        $this->webhook(null, $payment, null, $amount, 'processed', $extra);
        $record = $this->flagged($payment)->firstOrFail();
        $this->adjustRecord($admin, $record->id)->assertOk();

        return GatewayRefundEntry::where('payment_id', $payment->id)
            ->orderByDesc('id')->firstOrFail();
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

    private function fakeRefreshList(array $items): void
    {
        Http::fake(function ($request) use ($items) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? $items : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
    }

    // 1a: own refresh, complete list WITHOUT the possible-duplicate
    // id: absence must not auto-dismiss the flag or its delta.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_own_refresh_preserves_possible_duplicate(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000);
        $refundId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
        ]);
        $this->webhook(null, $payment, 992001, 20000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('5000.00', (string) ($record->payload['delta_amount'] ?? ''));

        $this->fakeRefreshList([]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);

        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Delta exit still truthful after the sweep.
        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 1b: sibling refresh whose list CONTAINS the possible-duplicate
    // id processed (naming the sibling): the flag survives, the
    // sibling is not settled by that money, accounting moves once.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_sibling_refresh_list_contains_id_preserves(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000);
        $siblingId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($siblingId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
        ]);
        $this->webhook(null, $payment, 992002, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));

        $this->fakeRefreshList([[
            'id' => 992002, 'amount' => 1500000, 'status' => 'processed',
            'merchant_note' => 'Refund #' . $siblingId . ': parent request',
        ]]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$siblingId}/refresh")
            ->assertStatus(502);

        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($siblingId)->status);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());

        // Merge exit (same money) still works after the sweep.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Same refund as the no-id adjustment.',
                'expected_amount' => 15000,
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 2a: same instant + same note must not override a differing
    // stable gateway reference.
    #[\PHPUnit\Framework\Attributes\Test]
    public function differing_stable_ref_not_merged_by_same_instant(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'flw_ref' => 'FLW-PD-A',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PD-B',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Admin proves distinct: full amount accounts on top.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust_distinct', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
                'reason' => 'Two dashboard refunds, different references.',
            ])->assertOk();
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('30000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 2b: same instant must not override a differing note.
    #[\PHPUnit\Framework\Attributes\Test]
    public function differing_note_not_merged_by_same_instant(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 2c: a date-only (truncated) stamp is not strong evidence: it
    // cannot merge money whose note distinguishes it.
    #[\PHPUnit\Framework\Attributes\Test]
    public function date_only_stamp_not_strong_evidence(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19',
        ]);

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Minute-truncated stamp likewise is not strong evidence.
        [, , , , $paymentB] = $this->makePaidPayment(50000);
        $this->adjustNoId($paymentB, $admin, 15000, [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19 10:00',
        ]);
        $this->webhook(null, $paymentB, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19 10:00',
        ]);
        $recordB = $this->flagged($paymentB)->firstOrFail();
        $this->assertTrue((bool) ($recordB->payload['possible_duplicate'] ?? false));
        $this->assertSame('15000.00', (string) $paymentB->fresh()->refunded_amount);
    }

    // 2d: a generic note overlap must not override a differing
    // stable reference.
    #[\PHPUnit\Framework\Attributes\Test]
    public function generic_note_not_override_differing_stable_ref(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'flw_ref' => 'FLW-PD-G1',
            'merchant_note' => 'Dashboard refund',
        ]);

        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PD-G2',
            'merchant_note' => 'Dashboard refund',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 2e: retained-evidence union cannot widen the collision: values
    // retained from a stable-ref-matched replay do not let a signal
    // with a DIFFERENT stable ref merge on those retained values.
    #[\PHPUnit\Framework\Attributes\Test]
    public function retained_union_does_not_widen_collision(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'flw_ref' => 'FLW-PD-U1',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        // Stable-ref replay carrying new note/stamp: same entry,
        // evidence union grows.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PD-U1',
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($payment));

        // Distinct money matching only the retained secondary
        // values, with its own stable ref: flagged, never merged.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PD-U2',
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 3: adjust_distinct entry is weak-identity visible with
    // retained evidence; a later gateway id whose evidence overlaps
    // it (but whose amount exactly matches the OTHER entry) flags
    // the distinct entry with a delta exit.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjust_distinct_visible_and_id_arrival_delta(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $alpha = $this->adjustNoId($payment, $admin, 15000, [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);

        $this->webhook(null, $payment, null, 10000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-20T10:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust_distinct', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
                'reason' => 'Dashboard shows a second, separate refund.',
            ])->assertOk();
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);

        $distinct = GatewayRefundEntry::where('payment_id', $payment->id)
            ->whereKeyNot($alpha->id)->firstOrFail();
        $this->assertStringStartsWith('no-id:', (string) $distinct->gateway_entry_id);
        $this->assertSame('10000.00', (string) $distinct->accounted_amount);
        $evidence = $distinct->identity_evidence ?? [];
        $this->assertContains('dashboard refund beta', $evidence['note_texts'] ?? []);

        // Identical no-id replay matches the distinct entry's
        // retained identity: no second entry, no flag.
        $this->webhook(null, $payment, null, 10000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-20T10:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame(2, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);

        // Later id arrival: amount exactly matches alpha (15000) but
        // evidence overlaps the distinct entry — evidence wins.
        $this->webhook(null, $payment, 992101, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-20T10:00:00Z',
        ]);
        $flagged = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($flagged->payload['possible_duplicate'] ?? false));
        $this->assertSame((int) $distinct->id,
            (int) ($flagged->payload['possible_duplicate_of_entry_id'] ?? 0));
        $this->assertSame('10000.00', (string) ($flagged->payload['accounted_amount'] ?? ''));
        $this->assertSame('5000.00', (string) ($flagged->payload['delta_amount'] ?? ''));

        $this->adjustRecord($admin, $flagged->id)->assertOk();
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('30000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 4a: pending possible duplicate -> failed closes truthfully;
    // a later processed signal re-flags the SAME single record and
    // the delta exit accounts exactly once.
    #[\PHPUnit\Framework\Attributes\Test]
    public function possible_duplicate_pending_failed_then_processed(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->webhook($refundId, $payment, 992201, 20000, 'pending');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('pending', $record->payload['gateway_status'] ?? null);

        $this->webhook($refundId, $payment, 992201, 20000, 'failed');
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        $this->webhook($refundId, $payment, 992201, 25000, 'processed');
        $reflagged = $this->flagged($payment)->firstOrFail();
        $this->assertSame((int) $record->id, (int) $reflagged->id);
        $this->assertTrue((bool) ($reflagged->payload['possible_duplicate'] ?? false));
        $this->assertSame('5000.00', (string) ($reflagged->payload['delta_amount'] ?? ''));

        $this->adjustRecord($admin, $reflagged->id)->assertOk();
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // 4b: processed possible duplicate -> failed signal contradicts
    // the processed sighting: the record stays flagged and the
    // delta exit is not poisoned by a minted failed entry.
    #[\PHPUnit\Framework\Attributes\Test]
    public function possible_duplicate_processed_then_failed_exits(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->webhook($refundId, $payment, 992202, 25000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));

        $this->webhook($refundId, $payment, 992202, 25000, 'failed');
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));

        // Processed replay under the adopted id is a no-op.
        $this->webhook($refundId, $payment, 992202, 25000, 'processed');
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
    }

    // 4c: pending possible duplicate reported failed as the
    // refresh match for a sibling: flag closes truthfully, the
    // sibling is not settled by it, accounting does not move.
    #[\PHPUnit\Framework\Attributes\Test]
    public function possible_duplicate_failed_as_refresh_match(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000);
        $siblingId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($siblingId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
        ]);
        $this->webhook(null, $payment, 992203, 15000, 'pending');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));

        $this->fakeRefreshList([[
            'id' => 992203, 'amount' => 1500000, 'status' => 'failed',
            'merchant_note' => 'Refund #' . $siblingId . ': parent request',
        ]]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$siblingId}/refresh")
            ->assertStatus(502);

        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame('failed', $record->fresh()->payload['gateway_status'] ?? null);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($siblingId)->status);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
    }

    // P2a: id -> no-id symmetric: a no-id signal after an
    // id-accounted entry is a possible duplicate (delta/merge),
    // not a plain full-amount adjust.
    #[\PHPUnit\Framework\Attributes\Test]
    public function id_to_no_id_symmetric_possible_duplicate(): void
    {
        [, $invoice, $payment, , $admin] = $this->settleRefund(50000, 20000, 992301);
        $this->webhook(null, $payment, null, 20000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('20000.00', (string) ($record->payload['accounted_amount'] ?? ''));
        $this->assertSame('0.00', (string) ($record->payload['delta_amount'] ?? ''));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());

        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // P2b: expected_amount is required server-side for merge and
    // for plain dismiss; a stale expected amount aborts 409.
    #[\PHPUnit\Framework\Attributes\Test]
    public function expected_amount_required_for_merge_and_dismiss(): void
    {
        [, , $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->webhook($refundId, $payment, 992401, 20000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Same money as the manual confirmation.',
            ])->assertStatus(422);
        $this->assertSame('flagged', $record->fresh()->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Same money as the manual confirmation.',
                'expected_amount' => 15000,
            ])->assertStatus(409);
        $this->assertSame('flagged', $record->fresh()->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Same money as the manual confirmation.',
                'expected_amount' => 20000,
            ])->assertOk();
        $this->assertCount(0, $this->flagged($payment));

        // Plain dismiss likewise requires the review CAS amount.
        [, , , , $paymentB] = $this->makePaidPayment(50000);
        $this->webhook(null, $paymentB, 992402, 10000, 'processed');
        $plain = $this->flagged($paymentB)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$plain->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Proven not paid out.',
            ])->assertStatus(422);
        $this->assertSame('flagged', $plain->fresh()->status);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$plain->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Proven not paid out.',
                'expected_amount' => 10000,
            ])->assertOk();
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

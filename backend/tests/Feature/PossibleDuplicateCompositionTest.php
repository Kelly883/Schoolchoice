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

    // Pre-enablement 1a: pair-aware retained evidence. Entry seen as
    // alpha@T1, union grows to beta@T2 via a stable-ref replay; the
    // cross-pair alpha@T2 (note from one sighting, instant from the
    // other, never seen together) is distinct-money suspect: flagged
    // possible-duplicate, never silently merged. Exact pairs replay
    // silently. Truth if distinct: 30000 out, not 15000.
    #[\PHPUnit\Framework\Attributes\Test]
    public function cross_pair_evidence_not_silently_merged(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'flw_ref' => 'FLW-PAIR-1',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        // Stable-ref replay: same entry, union grows beta@T2.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PAIR-1',
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($payment));
        // Exact pairs seen together replay silently.
        foreach ([['alpha', '10'], ['beta', '11']] as [$note, $hour]) {
            $this->webhook(null, $payment, null, 15000, 'processed', [
                'merchant_note' => 'Dashboard refund ' . $note,
                'created_at' => "2026-12-19T{$hour}:00:00Z",
            ]);
            $this->assertCount(0, $this->flagged($payment));
        }
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Cross-pair alpha@T2: flagged, accounting does not move.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Admin proves distinct: full amount accounts on top (30k truth).
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust_distinct',
                'expected_amount' => PaymentReconciliation::whereKey($record->id)->value('amount'),
                'reason' => 'Second dashboard refund, cross-pair evidence.',
            ])->assertOk();
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('30000.00', (string) $payment->fresh()->refunded_amount);
    }

    // Pre-enablement 1b: suspect selection penalizes distinguishing
    // evidence. Entry A (20000) overlaps note+instant but its stable
    // ref contradicts the signal; entry B (10000) overlaps the note
    // with no contradiction. Reward-only scoring picks A and presents
    // a -5000 delta (adjust would CUT accounted); penalized scoring
    // picks B and presents +5000.
    #[\PHPUnit\Framework\Attributes\Test]
    public function suspect_scoring_penalizes_distinguishing_evidence(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $b = $this->adjustNoId($payment, $admin, 10000, [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T09:00:00Z',
        ]);
        $this->webhook(null, $payment, null, 20000, 'processed', [
            'flw_ref' => 'FLW-SUSPECT-A',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust_distinct',
                'expected_amount' => PaymentReconciliation::whereKey($record->id)->value('amount'),
                'reason' => 'Separate larger dashboard refund.',
            ])->assertOk();
        $this->assertSame('30000.00', (string) $payment->fresh()->refunded_amount);

        // Gateway-id signal overlapping A on note+instant, stable ref
        // contradicting A, note overlapping B with no contradiction.
        $this->webhook(null, $payment, 993001, 15000, 'processed', [
            'flw_ref' => 'FLW-SUSPECT-SIGNAL',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $flagged = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($flagged->payload['possible_duplicate'] ?? false));
        $this->assertSame((int) $b->id,
            (int) ($flagged->payload['possible_duplicate_of_entry_id'] ?? 0));
        $this->assertSame('10000.00', (string) ($flagged->payload['accounted_amount'] ?? ''));
        $this->assertSame('5000.00', (string) ($flagged->payload['delta_amount'] ?? ''));

        // Delta exit adds exactly the presented delta, never cuts.
        $this->adjustRecord($admin, $flagged->id)->assertOk();
        $this->assertSame('35000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame('15000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    // Pre-enablement 1c: own-refresh present-failed closure. The
    // possible duplicate hangs off a PROCESSED (manual-confirmed)
    // refund, whose refresh previously no-opped without polling.
    // Absence in the list must not dismiss it; the list showing it
    // failed closes it truthfully, refund stays processed.
    #[\PHPUnit\Framework\Attributes\Test]
    public function own_refresh_list_failed_closes_pending_possible_duplicate(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->webhook($refundId, $payment, 993101, 20000, 'pending');
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('pending', $record->payload['gateway_status'] ?? null);

        // Own refresh, complete list WITHOUT the id: absence never
        // auto-dismisses a possible-duplicate flag.
        $items = [];
        Http::fake(function ($request) use (&$items) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? $items : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh");
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame(Refund::STATUS_PROCESSED, Refund::find($refundId)->status);

        // Own refresh list shows it failed: closes truthfully.
        $items = [[
            'id' => 993101, 'amount' => 2000000, 'status' => 'failed',
            'merchant_note' => 'Refund #' . $refundId . ': parent request',
        ]];
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh");
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame('failed', $record->fresh()->payload['gateway_status'] ?? null);
        $this->assertSame(Refund::STATUS_PROCESSED, Refund::find($refundId)->status);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
    }

    // Adversarial re-probe (pre-enablement): cross-pair variants and
    // exits. Severity target: flagged, never silent.
    #[\PHPUnit\Framework\Attributes\Test]
    public function reprobe_cross_pair_reverse_and_id_signal_flag(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'flw_ref' => 'FLW-PAIR-2',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PAIR-2',
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        // Reverse cross-pair beta@T1.
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertTrue((bool) ($record->payload['possible_duplicate'] ?? false));
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        // Merge exit (admin proves same money): accounting unmoved,
        // pair adopted, identical replay does not re-flag.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'reason' => 'Same refund re-reported with crossed evidence.',
                'expected_amount' => 15000,
            ])->assertOk();
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reprobe_cross_pair_correction_delta_and_pending_failed(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->adjustNoId($payment, $admin, 15000, [
            'flw_ref' => 'FLW-PAIR-3',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PAIR-3',
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        // Cross-pair at a corrected amount: delta presented, adjust
        // accounts the delta exactly once.
        $this->webhook(null, $payment, null, 18000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertSame('3000.00', (string) ($record->payload['delta_amount'] ?? ''));
        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('18000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame('32000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertCount(0, $this->flagged($payment));

        // Pending cross-pair -> failed closes; processed re-flags
        // the same single record.
        [, , , , $paymentB] = $this->makePaidPayment(50000);
        $this->adjustNoId($paymentB, $admin, 15000, [
            'flw_ref' => 'FLW-PAIR-4',
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T10:00:00Z',
        ]);
        $this->webhook(null, $paymentB, null, 15000, 'processed', [
            'flw_ref' => 'FLW-PAIR-4',
            'merchant_note' => 'Dashboard refund beta',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $this->webhook(null, $paymentB, 993201, 15000, 'pending', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $pending = $this->flagged($paymentB)->firstOrFail();
        $this->assertTrue((bool) ($pending->payload['possible_duplicate'] ?? false));
        $this->webhook(null, $paymentB, 993201, 15000, 'failed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $this->assertCount(0, $this->flagged($paymentB));
        $this->assertSame('resolved_dismissed', $pending->fresh()->status);
        $this->webhook(null, $paymentB, 993201, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
            'created_at' => '2026-12-19T11:00:00Z',
        ]);
        $reflagged = $this->flagged($paymentB)->firstOrFail();
        $this->assertSame((int) $pending->id, (int) $reflagged->id);
        $this->assertSame('15000.00', (string) $paymentB->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reprobe_own_refresh_processed_then_failed_contradiction(): void
    {
        [, , $payment, $refundId, $admin] = $this->manualSettle(50000, 20000);
        $this->webhook($refundId, $payment, 993301, 25000, 'pending');
        $record = $this->flagged($payment)->firstOrFail();
        $items = [[
            'id' => 993301, 'amount' => 2500000, 'status' => 'processed',
            'merchant_note' => 'Refund #' . $refundId . ': parent request',
        ]];
        Http::fake(function ($request) use (&$items) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? $items : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh");
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame('processed', $record->fresh()->payload['gateway_status'] ?? null);
        $this->assertSame('5000.00', (string) ($record->fresh()->payload['delta_amount'] ?? ''));
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        // Later failed list contradicts the processed sighting:
        // stays flagged, delta exit unpoisoned.
        $items = [[
            'id' => 993301, 'amount' => 2500000, 'status' => 'failed',
            'merchant_note' => 'Refund #' . $refundId . ': parent request',
        ]];
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh");
        $this->assertSame('flagged', $record->fresh()->status);
        $this->adjustRecord($admin, $record->id)->assertOk();
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertCount(0, $this->flagged($payment));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reprobe_evidence_score_unit(): void
    {
        $ledger = app(\App\Features\Payments\Services\GatewayRefundLedger::class);
        $signal = [
            'stable_refs' => ['SB'], 'note_texts' => ['alpha'],
            'created_instants' => [2000],
            'pairs' => [['stable_ref' => 'SB', 'note_text' => 'alpha',
                'created_instant' => 2000]],
        ];
        $contradicted = [
            'stable_refs' => ['SA'], 'note_texts' => ['alpha'],
            'created_instants' => [2000],
            'pairs' => [['stable_ref' => 'SA', 'note_text' => 'alpha',
                'created_instant' => 2000]],
        ];
        $clean = [
            'stable_refs' => [], 'note_texts' => ['alpha'],
            'created_instants' => [1000],
            'pairs' => [['stable_ref' => null, 'note_text' => 'alpha',
                'created_instant' => 1000]],
        ];
        // Note+instant overlap (100) minus stable contradiction
        // (-100) = 0, below note overlap minus instant
        // contradiction (60-40=20).
        $this->assertSame(0, $ledger->evidenceScore($signal, $contradicted));
        $this->assertSame(20, $ledger->evidenceScore($signal, $clean));
        // Cross-pair union: each value present, never together.
        $cross = [
            'stable_refs' => [], 'note_texts' => ['alpha', 'beta'],
            'created_instants' => [1000, 2000],
            'pairs' => [
                ['stable_ref' => null, 'note_text' => 'alpha', 'created_instant' => 1000],
                ['stable_ref' => null, 'note_text' => 'beta', 'created_instant' => 2000],
            ],
        ];
        $noStable = $signal;
        $noStable['stable_refs'] = [];
        $this->assertFalse($ledger->evidencePairSeenTogether($noStable, $cross));
        $this->assertSame(50, $ledger->evidenceScore($noStable, $cross)); // 60+40-50
        $exact = $cross;
        $exact['pairs'][] = ['stable_ref' => null, 'note_text' => 'alpha',
            'created_instant' => 2000];
        $this->assertTrue($ledger->evidencePairSeenTogether($noStable, $exact));
        $this->assertSame(100, $ledger->evidenceScore($noStable, $exact));
        // Legacy union without pairs: pair unproven.
        $legacy = $cross;
        $legacy['pairs'] = [];
        $this->assertFalse($ledger->evidencePairSeenTogether($noStable, $legacy));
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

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
 * Dismissal / conflict / unmatched remediation regressions.
 * All gateway traffic is Http::fake'd or signed test webhooks.
 */
class DismissalConflictUnmatchedTest extends TestCase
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

    private function webhook(?int $refundId, Payment $payment, ?int $entryId, int $amount, string $status): void
    {
        $data = [
            'amount' => $amount * 100, 'status' => $status,
            'transaction' => ['reference' => $payment->gateway_reference],
        ];
        if ($entryId !== null) {
            $data['id'] = $entryId;
        }
        if ($refundId !== null) {
            $data['merchant_note'] = 'Refund #' . $refundId . ': parent request';
        }
        $this->postPaystackWebhook(['event' => 'refund.' . $status, 'data' => $data])
            ->assertOk();
    }

    // P1-1: dismissed duplicate never resurrects via replay/correction/accept.
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_duplicate_excluded_from_correction_and_accept(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 960001);

        $this->webhook($refundId, $payment, 960002, 10000, 'processed');
        $this->assertSame('30000.00', (string) Refund::find($refundId)->gateway_amount);

        // Proof-dismiss the duplicate component.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
                'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard: duplicate never paid out',
            ])->assertOk()->assertJsonPath('data.amount', '20000.00');
        $duplicate = GatewayRefundEntry::where('gateway_entry_id', '960002')->firstOrFail();
        $this->assertSame('dismissed', $duplicate->resolution);

        // Replay of the same processed duplicate does not resurrect it.
        $this->webhook($refundId, $payment, 960002, 10000, 'processed');
        $this->assertFalse(Refund::find($refundId)->isPostSettlementCorrection());
        $this->assertSame('dismissed', $duplicate->fresh()->resolution);
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());

        // Correction on the original: adjudicated total is 25k, not 35k.
        $this->webhook($refundId, $payment, 960001, 25000, 'processed');
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isPostSettlementCorrection());
        $this->assertSame('25000.00', (string) $refund->gateway_amount);
        $this->withHeaders($admin)->getJson("/api/v1/admin/refunds/{$refundId}")
            ->assertOk()
            ->assertJsonPath('data.gateway_processed_total', '25000.00')
            ->assertJsonPath('data.gateway_accounted_total', '20000.00');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '25000.00');
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
        $duplicate->refresh();
        $this->assertSame('dismissed', $duplicate->resolution);
        $this->assertSame('0.00', (string) $duplicate->accounted_amount);
        $this->assertSame(2500000, Refund::find($refundId)->effectiveReservedKobo());
    }

    // P1-2: dismissed pending amount increase supersedes dismissal.
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_pending_amount_increase_reflags_and_rereserves(): void
    {
        [$token, , $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 960101);

        $this->webhook($refundId, $payment, 960102, 10000, 'pending');
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Gateway dashboard shows duplicate cancelled.',
            ])->assertOk();
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());

        // Same-amount replay stays dismissed.
        $this->webhook($refundId, $payment, 960102, 10000, 'pending');
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());

        // Amount increase supersedes: re-flagged, re-reserved at max.
        $this->webhook($refundId, $payment, 960102, 40000, 'pending');
        $entry = GatewayRefundEntry::where('gateway_entry_id', '960102')->firstOrFail();
        $this->assertNull($entry->resolution);
        $this->assertSame('40000.00', (string) $entry->max_pending_amount);
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame('40000.00', (string) $record->fresh()->amount);
        $this->assertSame(6000000, Refund::find($refundId)->effectiveReservedKobo());
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 1000,
                'reason' => 'Blocked by re-flagged duplicate.',
            ])->assertStatus(422);

        // Dismiss again at the new figure; replay stays dismissed,
        // then a processed landing supersedes again.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Gateway confirms the 40k duplicate was cancelled.',
            ])->assertOk();
        $this->webhook($refundId, $payment, 960102, 40000, 'pending');
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->webhook($refundId, $payment, 960102, 40000, 'processed');
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame('60000.00', (string) Refund::find($refundId)->gateway_amount);
    }

    // P1-3: note-vs-reference misroute parks the correct refund.
    #[\PHPUnit\Framework\Attributes\Test]
    public function note_vs_reference_misroute_parks_correct_refund(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $correctId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($correctId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => '960201',
        ]);
        $otherId = $this->requestRefund($token, $payment->id, 10000);

        // Entry id belongs to the correct refund; note names the other.
        $this->webhook($otherId, $payment, 960201, 25000, 'processed');

        $correct = Refund::find($correctId);
        $this->assertTrue($correct->isParkedMismatch());
        $this->assertSame('25000.00', (string) $correct->gateway_amount);
        $this->assertSame(Refund::STATUS_REQUESTED, Refund::find($otherId)->status);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '960201')->firstOrFail();
        $this->assertSame($correctId, (int) $entry->refund_id);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$correctId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '25000.00');
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-3: conflict record adjust/dismiss cannot steal/drop sibling entry.
    #[\PHPUnit\Framework\Attributes\Test]
    public function conflict_record_adjust_and_dismiss_respect_entry_ownership(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $siblingId = $this->requestRefund($token, $payment->id, 20000);
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 960301, 'amount' => 2000000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$siblingId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $otherId = $this->requestRefund($token, $payment->id, 10000);

        // Legacy/probe conflict shape: record on the other refund,
        // payload pointing at the sibling's original entry.
        $conflict = PaymentReconciliation::create([
            'gateway' => 'paystack',
            'gateway_reference' => '960301:conflict:' . $otherId,
            'payment_id' => $payment->id,
            'refund_id' => $otherId,
            'amount' => 20000,
            'currency' => 'NGN',
            'status' => 'flagged',
            'reason' => 'duplicate_gateway_refund',
            'payload' => [
                'gateway_status' => 'processed',
                'gateway_refund_id' => '960301',
                'conflicting_refund_id' => $siblingId,
            ],
        ]);

        // Adjust must not steal the sibling entry / double-account it.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($conflict->id)->value('amount'),
            ])->assertStatus(422);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '960301')->firstOrFail();
        $this->assertSame($siblingId, (int) $entry->refund_id);
        $this->assertSame('20000.00', (string) $entry->accounted_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(2, Refund::where('payment_id', $payment->id)->count());

        // Dismiss is the exit for the conflict record, but it must
        // not dismiss the sibling original or drop its reservation.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $conflict->fresh()->amount,
                'reason' => 'Entry belongs to the sibling refund; misrouted note.',
            ])->assertOk()->assertJsonPath('data.status', 'resolved_dismissed');
        $entry->refresh();
        $this->assertNotSame('dismissed', $entry->resolution);
        $this->assertSame(2000000, Refund::find($siblingId)->effectiveReservedKobo());
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-4: no-id unmatched replays dedupe and adjust unblocks.
    #[\PHPUnit\Framework\Attributes\Test]
    public function no_id_unmatched_replays_dedupe_and_adjust_unblocks(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'processed');
        $this->webhook(null, $payment, null, 10000, 'processed');

        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 10000,
                'reason' => 'Blocked by unmatched refund.',
            ])->assertStatus(422);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk()->assertJsonPath('data.status', 'resolved_adjusted');
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('10000.00', (string) $entry->accounted_amount);
        $this->assertSame('40000.00', (string) $invoice->fresh()->paid_amount);
        // Unblocked: the remaining balance is refundable.
        $this->requestRefund($token, $payment->id, 40000);
    }

    // P1-4: processed -> failed unmatched stays resolvable.
    #[\PHPUnit\Framework\Attributes\Test]
    public function unmatched_processed_then_failed_stays_resolvable(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, 960401, 12000, 'processed');
        $this->webhook(null, $payment, 960401, 12000, 'failed');

        $entry = GatewayRefundEntry::where('gateway_entry_id', '960401')->firstOrFail();
        $this->assertSame('processed', $entry->status);
        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk()->assertJsonPath('data.status', 'resolved_adjusted');
        $this->assertSame('38000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-4: unknown payment -> known payment transition re-flags with exit.
    #[\PHPUnit\Framework\Attributes\Test]
    public function unmatched_unknown_to_known_payment_reflags_with_exit(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 960501, 'amount' => 1000000, 'status' => 'processed',
                'transaction' => ['reference' => 'PAY-UNKNOWN-REF'],
            ],
        ])->assertOk();
        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->assertNull($record->payment_id);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Unknown transaction; handled in gateway dashboard.',
            ])->assertOk();

        // The payment becomes known: pending signal for the same
        // entry must flag again (not strand an unmatched entry).
        $this->webhook(null, $payment, 960501, 10000, 'pending');
        $record->refresh();
        $this->assertSame('flagged', $record->status);
        $this->assertSame($payment->id, (int) $record->payment_id);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '960501')->firstOrFail();
        $this->assertSame($payment->id, (int) $entry->payment_id);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 45000,
                'reason' => 'Exceeds with unmatched reserved.',
            ])->assertStatus(422);

        // Dismiss exit actually unblocks.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Gateway confirms this entry was cancelled.',
            ])->assertOk();
        $this->requestRefund($token, $payment->id, 50000);
    }

    // P1-5: manual-confirm accounts processed duplicates.
    #[\PHPUnit\Framework\Attributes\Test]
    public function manual_confirm_accounts_processed_duplicate(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $admin = $this->adminHeaders();

        // Original entry pending in ledger, but no stored gateway
        // reference on the refund (manual-confirm territory), then a
        // processed duplicate naming this refund.
        $this->webhook($refundId, $payment, 960601, 10000, 'pending');
        Refund::whereKey($refundId)->update(['gateway_refund_reference' => null]);
        $this->webhook($refundId, $payment, 960602, 10000, 'processed');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard original refund',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '20000.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $duplicate = GatewayRefundEntry::where('gateway_entry_id', '960602')->firstOrFail();
        $this->assertSame('10000.00', (string) $duplicate->accounted_amount);
        $this->assertSame(
            'resolved_adjusted',
            PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
                ->firstOrFail()->status,
        );
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());
        // Cap truthful: 30k remains, 31k does not.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 31000,
                'reason' => 'Exceeds remaining balance.',
            ])->assertStatus(422);
        $this->requestRefund($token, $payment->id, 30000);
    }

    // P1-5b: manual-confirm with pending duplicate stays flagged/reserved.
    #[\PHPUnit\Framework\Attributes\Test]
    public function manual_confirm_pending_duplicate_stays_flagged(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $admin = $this->adminHeaders();
        $this->webhook($refundId, $payment, 960701, 10000, 'pending');
        Refund::whereKey($refundId)->update(['gateway_refund_reference' => null]);
        $this->webhook($refundId, $payment, 960702, 5000, 'pending');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard original refund',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '10000.00');
        $this->assertSame('40000.00', (string) $invoice->fresh()->paid_amount);
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame(1500000, Refund::find($refundId)->effectiveReservedKobo());
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 36000,
                'reason' => 'Exceeds with pending duplicate reserved.',
            ])->assertStatus(422);
    }

    // P2: refresh list with dismissed processed duplicate is consistent.
    #[\PHPUnit\Framework\Attributes\Test]
    public function refresh_dismissed_processed_duplicate_does_not_reflag_or_block(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => '960801',
        ]);
        $admin = $this->adminHeaders();
        $this->webhook($refundId, $payment, 960802, 10000, 'processed');
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Duplicate proven not paid out.',
            ])->assertOk();

        Http::fake(function ($request) use ($refundId) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [
                ['id' => 960801, 'amount' => 2000000, 'status' => 'pending',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
                ['id' => 960802, 'amount' => 1000000, 'status' => 'processed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
            ] : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
        $response = $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertOk();
        $this->assertNull($response->json('data.gateway_error'));
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame(
            'dismissed',
            GatewayRefundEntry::where('gateway_entry_id', '960802')->firstOrFail()->resolution,
        );
    }

    // P2: dismissed pending duplicate does not block retry forever.
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_pending_duplicate_does_not_block_retry(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => '960901',
        ]);
        $admin = $this->adminHeaders();
        $this->webhook($refundId, $payment, 960902, 10000, 'pending');
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Duplicate proven cancelled.',
            ])->assertOk();
        $this->webhook($refundId, $payment, 960901, 20000, 'failed');
        $this->assertSame(Refund::STATUS_FAILED, Refund::find($refundId)->status);

        Http::fake(function ($request) use ($refundId) {
            if ($request->method() === 'POST') {
                return Http::response(['status' => true, 'data' => [
                    'id' => 960903, 'amount' => 2000000, 'status' => 'processed',
                ]], 200);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [
                ['id' => 960901, 'amount' => 2000000, 'status' => 'failed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
                ['id' => 960902, 'amount' => 1000000, 'status' => 'pending',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
            ] : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '20000.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
    }

    // P2: negative correction rejected, flagged, dismiss exit.
    #[\PHPUnit\Framework\Attributes\Test]
    public function negative_correction_is_rejected_and_flagged(): void
    {
        [$token, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 961001);

        $this->webhook($refundId, $payment, 961001, -5000, 'processed');
        $refund = Refund::find($refundId);
        $this->assertSame('20000.00', (string) $refund->amount);
        $this->assertSame(2000000, $refund->effectiveReservedKobo());
        $entry = GatewayRefundEntry::where('gateway_entry_id', '961001')->firstOrFail();
        $this->assertSame('20000.00', (string) $entry->amount);
        $record = PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->firstOrFail();

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertStatus(409);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Negative figure was a gateway reporting error.',
            ])->assertOk();
        $this->assertNotSame('dismissed', $entry->fresh()->resolution);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->requestRefund($token, $payment->id, 30000);
    }

    // P2: no-note ambiguous attribution is flagged, not guessed.
    #[\PHPUnit\Framework\Attributes\Test]
    public function no_note_ambiguous_attribution_is_flagged_not_guessed(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $firstId = $this->requestRefund($token, $payment->id, 10000);
        $secondId = $this->requestRefund($token, $payment->id, 10000);
        Refund::whereIn('id', [$firstId, $secondId])->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
        ]);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, 961101, 10000, 'processed');
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($firstId)->status);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($secondId)->status);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '961101')->firstOrFail();
        $this->assertNull($entry->refund_id);
        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);

        // Admin exit accounts it exactly once.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('10000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P2: accept provenance cannot be overwritten by mark_failed.
    #[\PHPUnit\Framework\Attributes\Test]
    public function accepted_provenance_cannot_be_marked_failed(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => '961201',
            'gateway_amount' => 25000,
            'gateway_processed_confirmed_at' => now(),
            'resolution' => 'accepted_gateway_amount',
            'amount' => 25000,
        ]);
        $admin = $this->adminHeaders();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
                'proof_confirmed' => true,
                'proof_reference' => 'Racing proof',
            ])->assertStatus(409);
        $this->assertSame('accepted_gateway_amount', Refund::find($refundId)->resolution);
    }

    // P2: backfill shape defects.
    #[\PHPUnit\Framework\Attributes\Test]
    public function migration_backfill_handles_conflict_pending_failed_and_adjustment_shapes(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);

        $settled = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 20000,
            'currency' => 'NGN', 'reason' => 'Legacy settled.',
            'status' => Refund::STATUS_PROCESSED, 'gateway' => 'paystack',
            'gateway_refund_reference' => '961301', 'gateway_amount' => 20000,
            'gateway_processed_confirmed_at' => now(), 'processed_at' => now(),
        ]);
        // Pending duplicate whose included_amount is stale: the
        // settled scalar is processed-only and must not be reduced.
        PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '961302',
            'payment_id' => $payment->id, 'refund_id' => $settled->id,
            'amount' => 10000, 'currency' => 'NGN', 'status' => 'flagged',
            'reason' => 'duplicate_gateway_refund',
            'payload' => ['gateway_status' => 'pending', 'included_amount' => '10000.00'],
        ]);
        // Failed duplicate record.
        PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '961303',
            'payment_id' => $payment->id, 'refund_id' => $settled->id,
            'amount' => 5000, 'currency' => 'NGN', 'status' => 'resolved_dismissed',
            'reason' => 'duplicate_gateway_refund',
            'payload' => ['gateway_status' => 'failed'],
        ]);
        // Conflict-shaped record pointing at another entry.
        PaymentReconciliation::create([
            'gateway' => 'paystack',
            'gateway_reference' => '961301:conflict:' . $settled->id,
            'payment_id' => $payment->id, 'refund_id' => $settled->id,
            'amount' => 20000, 'currency' => 'NGN', 'status' => 'flagged',
            'reason' => 'duplicate_gateway_refund',
            'payload' => ['gateway_status' => 'processed', 'gateway_refund_id' => '961301'],
        ]);
        // Adjustment refund created by adjust: its entry is its original.
        $adjustment = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 10000,
            'currency' => 'NGN', 'reason' => 'Reconciliation adjustment.',
            'status' => Refund::STATUS_PROCESSED, 'gateway' => 'paystack',
            'gateway_refund_reference' => '961304', 'gateway_amount' => 10000,
            'gateway_processed_confirmed_at' => now(), 'processed_at' => now(),
            'resolution' => 'reconciliation_adjusted',
        ]);
        PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '961304',
            'payment_id' => $payment->id, 'refund_id' => $adjustment->id,
            'amount' => 10000, 'currency' => 'NGN', 'status' => 'resolved_adjusted',
            'reason' => 'duplicate_gateway_refund',
            'payload' => ['gateway_status' => 'processed'],
        ]);

        GatewayRefundEntry::query()->delete();
        $migration = require database_path(
            'migrations/0001_01_01_000092_gateway_refund_entries_ledger.php'
        );
        $migration->up();
        $count = GatewayRefundEntry::count();
        $migration->up();
        $this->assertSame($count, GatewayRefundEntry::count());

        $original = GatewayRefundEntry::where('gateway_entry_id', '961301')->firstOrFail();
        $this->assertSame('original', $original->kind);
        $this->assertSame('20000.00', (string) $original->amount);
        $this->assertSame('20000.00', (string) $original->accounted_amount);
        $this->assertSame(
            0,
            GatewayRefundEntry::where('gateway_entry_id', 'like', '%:conflict:%')->count(),
        );
        $pending = GatewayRefundEntry::where('gateway_entry_id', '961302')->firstOrFail();
        $this->assertSame('pending', $pending->status);
        $failed = GatewayRefundEntry::where('gateway_entry_id', '961303')->firstOrFail();
        $this->assertSame('failed', $failed->status);
        $adjusted = GatewayRefundEntry::where('refund_id', $adjustment->id)->get();
        $this->assertCount(1, $adjusted);
        $this->assertSame('original', $adjusted[0]->kind);
        $this->assertSame('10000.00', (string) $adjusted[0]->amount);
        $this->assertSame('10000.00', (string) $adjusted[0]->accounted_amount);
    }


    // Composition: dismissed pending decrease does not re-flag
    // (no new money beyond the dismissed maximum); failed revival
    // to pending does.
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_pending_decrease_and_failed_revival_reflag(): void
    {
        [, , $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 961401);
        $this->webhook($refundId, $payment, 961402, 10000, 'pending');
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Duplicate cancelled.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();

        // Lower pending replay: dismissal proof stands, no re-flag,
        // no reservation resurrection.
        $this->webhook($refundId, $payment, 961402, 5000, 'pending');
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());

        // Failed closes it; revival to pending re-flags with an exit.
        $this->webhook($refundId, $payment, 961402, 5000, 'failed');
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());
        $this->webhook($refundId, $payment, 961402, 5000, 'pending');
        $this->assertSame('flagged', $record->fresh()->status);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Duplicate cancelled again.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());
    }

    // Composition: adjust cannot steal a sibling duplicate entry.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjust_cannot_steal_sibling_duplicate_entry(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $siblingId = $this->requestRefund($token, $payment->id, 20000);
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 961501, 'amount' => 2000000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$siblingId}/approve")
            ->assertOk();
        $otherId = $this->requestRefund($token, $payment->id, 5000);
        $this->webhook($siblingId, $payment, 961502, 10000, 'processed');
        $conflict = PaymentReconciliation::create([
            'gateway' => 'paystack',
            'gateway_reference' => '961502:conflict:' . $otherId,
            'payment_id' => $payment->id,
            'refund_id' => $otherId,
            'amount' => 10000,
            'currency' => 'NGN',
            'status' => 'flagged',
            'reason' => 'duplicate_gateway_refund',
            'payload' => ['gateway_status' => 'processed', 'gateway_refund_id' => '961502'],
        ]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($conflict->id)->value('amount'),
            ])->assertStatus(422);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '961502')->firstOrFail();
        $this->assertSame($siblingId, (int) $entry->refund_id);
        $this->assertSame('0.00', (string) $entry->accounted_amount);
        // Correct exit: accept on the sibling accounts 30k once.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$siblingId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '30000.00');
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        // Conflict record still has its dismiss exit, entry untouched.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Entry belongs to sibling refund.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk();
        $this->assertSame('10000.00', (string) $entry->fresh()->accounted_amount);
    }

    // Composition: dismissed unmatched amount change re-flags.
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_unmatched_amount_change_reflags(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, 961601, 10000, 'processed');
        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Proven not paid out.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();
        $this->webhook(null, $payment, 961601, 10000, 'processed');
        $this->assertSame('resolved_dismissed', $record->fresh()->status);
        $this->webhook(null, $payment, 961601, 15000, 'processed');
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertSame('15000.00', (string) $record->fresh()->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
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

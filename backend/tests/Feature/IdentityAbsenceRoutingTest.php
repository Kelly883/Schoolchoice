<?php

namespace Tests\Feature;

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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Identity / absence / routing regressions:
 *  1. adjusted no-id entry keeps identity on replay/correction;
 *  2. refresh absence never kills post-fetch, synthetic no-id, or
 *     sibling-owned entries;
 *  3. stale unmatched routing is rechecked under the graph lock
 *     (adjust racing a correction keeps the delta exit);
 *  4. foreign entries never steal a refresh match via a local note;
 *  plus cheap P2s (conflict dismissal sticky, dismissed pending
 *  lower replay, stable-ref created_at variance, distinct note
 *  text, gateway-refused dismissal cap release).
 * Gateways are Http::fake'd / signed webhooks only.
 */
class IdentityAbsenceRoutingTest extends TestCase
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

    private function processingRefund(Payment $payment, string $token, int $amount, ?string $reference): int
    {
        $refundId = $this->requestRefund($token, $payment->id, $amount);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => $reference,
        ]);

        return $refundId;
    }

    private function fakeRefreshList(array $items, ?callable $duringFetch = null): void
    {
        $fired = false;
        Http::fake(function ($request) use ($items, $duringFetch, &$fired) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $page = $query['page'] ?? '1';
            if ($duringFetch !== null && !$fired && $page === '1') {
                $fired = true;
                $duringFetch();
            }
            $data = ($page === '1') ? $items : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
    }

    private function flagged(Payment $payment)
    {
        return PaymentReconciliation::where('payment_id', $payment->id)
            ->where('status', 'flagged')->orderBy('id')->get();
    }

    // P1-1: adjusted no-id entry, identical replay mints nothing.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjusted_no_id_identical_replay_no_second_entry(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        // Identical replay of the adjusted entry.
        $this->webhook(null, $payment, null, 15000, 'processed');

        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('15000.00', (string) $entry->accounted_amount);
        // Cap truthful: exactly the remaining balance is refundable.
        $this->requestRefund($token, $payment->id, 35000);
    }

    // P1-1: correction after adjustment is a delta-only record/exit.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjusted_no_id_correction_delta_only_exit(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();

        // Correction: gateway truth is now 20000, accounted 15000.
        $this->webhook(null, $payment, null, 20000, 'processed');

        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertSame('5000.00', (string) $delta->amount);
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);

        // Delta exit accounts exactly the delta: total 20000, never 35000.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$delta->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($delta->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('20000.00', (string) $entry->amount);
        $this->assertSame('20000.00', (string) $entry->accounted_amount);

        // Replay of the corrected figure is a no-op.
        $this->webhook(null, $payment, null, 20000, 'processed');
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $this->assertCount(0, $this->flagged($payment));
        $this->requestRefund($token, $payment->id, 30000);
    }

    // P1-2: synthetic no-id entry is absent from every id list; a
    // sibling refresh must not kill it or release its reservation.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_synthetic_no_id_entry_survives_sibling_refresh(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 10000, null);
        $this->webhook(null, $payment, null, 15000, 'processed');
        $entry = GatewayRefundEntry::where('payment_id', $payment->id)->firstOrFail();
        $this->assertStringStartsWith('no-id:', (string) $entry->gateway_entry_id);
        $this->fakeRefreshList([
            ['id' => 980010, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request'],
        ]);
        // Blocker surfaces; the synthetic entry stays flagged/reserved.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);

        $entry->refresh();
        $this->assertSame('processed', $entry->status);
        $this->assertNull($entry->resolution);
        $this->assertSame(1, $this->flagged($payment)
            ->where('gateway_reference', $entry->gateway_entry_id)->count());
        // Reservation not silently released: 15000 + 10000 reserved.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 25001,
                'reason' => 'Over reserved balance.',
            ])->assertStatus(422);
    }

    // P1-2: entry first seen after the list fetch started (concurrent
    // webhook landing mid-fetch) is never absence-closed.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_first_seen_after_fetch_start_survives(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 10000, null);

        $this->fakeRefreshList(
            [['id' => 980020, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request']],
            function () use ($payment, $refundId) {
                // Concurrent pending duplicate lands mid-fetch; it is
                // absent from the list snapshot being fetched.
                GatewayRefundEntry::create([
                    'refund_id' => $refundId, 'payment_id' => $payment->id,
                    'gateway' => 'paystack', 'gateway_entry_id' => '980021',
                    'merchant_note_refund_id' => $refundId,
                    'kind' => GatewayRefundEntry::KIND_DUPLICATE,
                    'status' => GatewayRefundEntry::STATUS_PENDING,
                    'amount' => '40000.00', 'max_pending_amount' => '40000.00',
                    'accounted_amount' => '0.00', 'source' => 'webhook',
                    'first_seen_at' => now(), 'last_seen_at' => now(),
                ]);
                PaymentReconciliation::create([
                    'gateway' => 'paystack', 'gateway_reference' => '980021',
                    'reason' => 'duplicate_gateway_refund',
                    'payment_id' => $payment->id, 'refund_id' => $refundId,
                    'amount' => '40000.00', 'currency' => 'NGN',
                    'status' => 'flagged',
                    'payload' => ['gateway_status' => 'pending',
                        'gateway_refund_id' => '980021'],
                ]);
            },
        );
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);

        $entry = GatewayRefundEntry::where('gateway_entry_id', '980021')->firstOrFail();
        $this->assertSame('pending', $entry->status);
        $this->assertNull($entry->resolution);
        $this->assertSame(4000000, $entry->reservedKobo());
        $this->assertSame(1, $this->flagged($payment)
            ->where('gateway_reference', '980021')->count());
    }

    // P1-2: entry that existed before the fetch but landed processed
    // during it is never absence-closed either.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_entry_changed_during_fetch_survives(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 10000, null);
        GatewayRefundEntry::create([
            'refund_id' => $refundId, 'payment_id' => $payment->id,
            'gateway' => 'paystack', 'gateway_entry_id' => '980031',
            'merchant_note_refund_id' => $refundId,
            'kind' => GatewayRefundEntry::KIND_DUPLICATE,
            'status' => GatewayRefundEntry::STATUS_PENDING,
            'amount' => '40000.00', 'max_pending_amount' => '40000.00',
            'accounted_amount' => '0.00', 'source' => 'webhook',
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '980031',
            'reason' => 'duplicate_gateway_refund',
            'payment_id' => $payment->id, 'refund_id' => $refundId,
            'amount' => '40000.00', 'currency' => 'NGN', 'status' => 'flagged',
            'payload' => ['gateway_status' => 'pending',
                'gateway_refund_id' => '980031'],
        ]);
        $this->assertSame(1, $this->flagged($payment)->count());

        $this->fakeRefreshList(
            [['id' => 980030, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request']],
            function () {
                // Pending duplicate lands processed mid-fetch.
                GatewayRefundEntry::where('gateway_entry_id', '980031')
                    ->update(['status' => 'processed', 'last_seen_at' => now()]);
                PaymentReconciliation::where('gateway_reference', '980031')
                    ->update(['payload' => json_encode([
                        'gateway_status' => 'processed',
                        'gateway_refund_id' => '980031',
                    ])]);
            },
        );
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);

        $entry = GatewayRefundEntry::where('gateway_entry_id', '980031')->firstOrFail();
        $this->assertSame('processed', $entry->status);
        $this->assertNull($entry->resolution);
        $this->assertSame(1, $this->flagged($payment)
            ->where('gateway_reference', '980031')->count());
    }

    // P1-2: refreshing one refund never absence-kills a sibling
    // refund's entries/records on the same payment.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_sibling_owned_entry_not_killed(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundA = $this->processingRefund($payment, $token, 10000, null);
        $refundB = $this->processingRefund($payment, $token, 10000, '980041');
        $this->webhook($refundB, $payment, 980042, 20000, 'pending');
        $this->assertSame(1, $this->flagged($payment)->count());

        $this->fakeRefreshList([
            ['id' => 980040, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundA . ': parent request'],
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundA}/refresh")
            ->assertStatus(502);

        $entry = GatewayRefundEntry::where('gateway_entry_id', '980042')->firstOrFail();
        $this->assertSame('pending', $entry->status);
        $this->assertNull($entry->resolution);
        $this->assertSame(2000000, $entry->reservedKobo());
        $this->assertSame(1, $this->flagged($payment)
            ->where('gateway_reference', '980042')->count());
    }

    // P1-3: stale unmatched routing decision (read before the graph
    // lock, adjust lands first) is rechecked under lock: the
    // correction delta keeps an exit instead of stranding as a
    // conflict. Simulated by invoking the unmatched unit directly
    // after the adjust, exactly the state a racing webhook reaches.
    #[\PHPUnit\Framework\Attributes\Test]
    public function routing_stale_unmatched_rechecked_after_adjust(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, 980101, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        $service = app(RefundService::class);
        $method = new \ReflectionMethod($service, 'recordUnmatchedSignal');
        $method->setAccessible(true);
        $method->invoke($service, 'paystack', '980101',
            $payment->gateway_reference, 2000000, 'processed', [
                'id' => 980101, 'amount' => 2000000, 'status' => 'processed',
                'transaction' => ['reference' => $payment->gateway_reference],
            ]);

        $entry = GatewayRefundEntry::where('gateway_entry_id', '980101')->firstOrFail();
        $this->assertSame('20000.00', (string) $entry->amount);
        $this->assertSame('15000.00', (string) $entry->accounted_amount);
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertSame('5000.00', (string) $delta->amount);
        $this->assertStringNotContainsString(':conflict:', $delta->gateway_reference);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$delta->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($delta->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P1-4: foreign entry carrying a local merchant note never
    // steals the refresh match; the genuine entry matches/settles.
    #[\PHPUnit\Framework\Attributes\Test]
    public function foreign_entry_with_local_note_excluded_from_refresh_match(): void
    {
        [$tokenA, , $paymentA, $refundA, $admin] = $this->settleRefund(50000, 10000, 980201);
        [, $tokenB, , $invoiceB, $paymentB] = $this->makePaidPayment(50000);
        $refundB = $this->processingRefund($paymentB, $tokenB, 10000, null);

        $this->fakeRefreshList([
            // Foreign: payment A's settled entry, note naming B's refund.
            ['id' => 980201, 'amount' => 1000000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundB . ': parent request'],
            // Genuine entry for B's refund.
            ['id' => 980202, 'amount' => 1000000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundB . ': parent request'],
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundB}/refresh");

        $refund = Refund::find($refundB);
        $this->assertSame(Refund::STATUS_PROCESSED, $refund->status);
        $this->assertSame('10000.00', (string) $refund->amount);
        $this->assertSame('40000.00', (string) $invoiceB->fresh()->paid_amount);
        $this->assertSame('10000.00', (string) $paymentB->fresh()->refunded_amount);

        $genuine = GatewayRefundEntry::where('gateway_entry_id', '980202')->firstOrFail();
        $this->assertSame($refundB, (int) $genuine->refund_id);
        $this->assertSame('10000.00', (string) $genuine->accounted_amount);
        $foreign = GatewayRefundEntry::where('gateway_entry_id', '980201')->firstOrFail();
        $this->assertSame($paymentA->id, (int) $foreign->payment_id);
        $this->assertSame($refundA, (int) $foreign->refund_id);
        $this->assertSame('10000.00', (string) $foreign->amount);
        $this->assertSame('10000.00', (string) $foreign->accounted_amount);

        // Foreign anomaly keeps a dismiss exit on B; no duplicate
        // record for the genuine entry.
        $flaggedB = $this->flagged($paymentB);
        $this->assertSame(0, $flaggedB->where('gateway_reference', '980202')->count());
        $conflict = $flaggedB->firstOrFail();
        $this->assertStringContainsString(':conflict:', $conflict->gateway_reference);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Foreign entry in list.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk();
        $this->requestRefund($tokenB, $paymentB->id, 40000);
        $this->requestRefund($tokenA, $paymentA->id, 40000);
    }

    // P2: conflict dismissal is sticky on identical replay; a changed
    // signal re-flags.
    #[\PHPUnit\Framework\Attributes\Test]
    public function conflict_dismissal_sticky_on_replay(): void
    {
        [$tokenA, , $paymentA, $refundA, $admin] = $this->settleRefund(50000, 20000, 980301);
        [, $tokenB, , , $paymentB] = $this->makePaidPayment(50000);

        $this->webhook($refundA, $paymentB, 980301, 35000, 'processed');
        $conflict = $this->flagged($paymentB)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Cross-payment anomaly proven false.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk();

        // Identical replay: dismissal stands, no re-flag.
        $this->webhook($refundA, $paymentB, 980301, 35000, 'processed');
        $this->assertCount(0, $this->flagged($paymentB));
        $this->assertSame('resolved_dismissed', $conflict->fresh()->status);

        // Changed amount: new truth re-flags with an exit.
        $this->webhook($refundA, $paymentB, 980301, 40000, 'processed');
        $reflagged = $this->flagged($paymentB)->firstOrFail();
        $this->assertSame('40000.00', (string) $reflagged->amount);
        $entryA = GatewayRefundEntry::where('gateway_entry_id', '980301')->firstOrFail();
        $this->assertSame('20000.00', (string) $entryA->amount);
    }

    // P2: dismissed pending duplicate, lower pending replay does not
    // re-flag or resurrect the reservation.
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_pending_lower_replay_no_reflag(): void
    {
        [$token, , $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 980401);
        $this->webhook($refundId, $payment, 980402, 20000, 'pending');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Pending duplicate cancelled.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();

        $this->webhook($refundId, $payment, 980402, 10000, 'pending');
        $entry = GatewayRefundEntry::where('gateway_entry_id', '980402')->firstOrFail();
        $this->assertSame('dismissed', $entry->resolution);
        $this->assertSame(0, $entry->reservedKobo());
        $this->assertCount(0, $this->flagged($payment));
        $this->requestRefund($token, $payment->id, 30000);
    }

    // P2: same stable ref with created_at variance is one identity.
    #[\PHPUnit\Framework\Attributes\Test]
    public function stable_ref_created_at_variance_same_identity(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'pending', [
            'flw_ref' => 'FLW-VAR-1', 'created_at' => '2026-12-19T10:00:00.000Z',
        ]);
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'flw_ref' => 'FLW-VAR-1', 'created_at' => '2026-12-19 11:00:00',
        ]);

        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $record = $this->flagged($payment)->firstOrFail();
        $this->assertSame('15000.00', (string) $record->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P2: distinct merchant-note text distinguishes no-id entries.
    #[\PHPUnit\Framework\Attributes\Test]
    public function distinct_note_text_not_merged(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        $this->webhook(null, $payment, null, 10000, 'processed', [
            'merchant_note' => 'Dashboard refund alpha',
        ]);
        $this->webhook(null, $payment, null, 15000, 'processed', [
            'merchant_note' => 'Dashboard refund beta',
        ]);

        $this->assertSame(2, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $records = $this->flagged($payment);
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

    // P2: dismissing the unclaimed record behind a gateway-refused
    // refund's pending entry releases the cap (or keeps it flagged
    // with an exit) — never stranded reserving with no record.
    #[\PHPUnit\Framework\Attributes\Test]
    public function gateway_refused_dismissal_releases_cap(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_FAILED,
            'resolution' => 'gateway_refused',
            'failure_reason' => 'Gateway refused the refund.',
        ]);
        GatewayRefundEntry::create([
            'refund_id' => $refundId, 'payment_id' => $payment->id,
            'gateway' => 'paystack', 'gateway_entry_id' => '980501',
            'merchant_note_refund_id' => $refundId,
            'kind' => GatewayRefundEntry::KIND_ORIGINAL,
            'status' => GatewayRefundEntry::STATUS_PENDING,
            'amount' => '20000.00', 'max_pending_amount' => '20000.00',
            'accounted_amount' => '0.00', 'source' => 'webhook',
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $record = PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '980501',
            'reason' => 'unclaimed_gateway_refund',
            'payment_id' => $payment->id, 'refund_id' => null,
            'amount' => '20000.00', 'currency' => 'NGN', 'status' => 'flagged',
            'payload' => ['gateway_status' => 'pending',
                'gateway_refund_id' => '980501'],
        ]);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Gateway refused; no money left.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk();

        $entry = GatewayRefundEntry::where('gateway_entry_id', '980501')->firstOrFail();
        $this->assertSame('dismissed', $entry->resolution);
        $this->assertSame(0, $entry->reservedKobo());
        $this->requestRefund($token, $payment->id, 50000);
    }

    // P1-1 variant: stable-ref adjusted entry correction is delta-only.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjusted_stable_ref_correction_delta_only(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 15000, 'processed', ['flw_ref' => 'FLW-ADJ-1']);
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();

        $this->webhook(null, $payment, null, 20000, 'processed', [
            'flw_ref' => 'FLW-ADJ-1', 'created_at' => '2026-12-19 12:00:00',
        ]);
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertSame('5000.00', (string) $delta->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$delta->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($delta->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P1-1 variant: downward correction after adjustment.
    #[\PHPUnit\Framework\Attributes\Test]
    public function adjusted_no_id_downward_correction_delta_exit(): void
    {
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, null, 20000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        $this->webhook(null, $payment, null, 15000, 'processed');
        $this->assertSame(1, GatewayRefundEntry::where('payment_id', $payment->id)->count());
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertSame('-5000.00', (string) $delta->amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$delta->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($delta->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P1-2 variant: own pending entry first seen mid-fetch blocks
    // proof-of-absence claim release.
    #[\PHPUnit\Framework\Attributes\Test]
    public function absence_post_fetch_own_pending_blocks_claim_release(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $refundId = $this->processingRefund($payment, $token, 10000, null);
        Refund::whereKey($refundId)->update([
            'claim_token' => 'stale-claim-token',
            'claim_claimed_at' => now()->subMinutes(30),
        ]);

        $this->fakeRefreshList([], function () use ($payment, $refundId) {
            GatewayRefundEntry::create([
                'refund_id' => $refundId, 'payment_id' => $payment->id,
                'gateway' => 'paystack', 'gateway_entry_id' => '980601',
                'merchant_note_refund_id' => $refundId,
                'kind' => GatewayRefundEntry::KIND_ORIGINAL,
                'status' => GatewayRefundEntry::STATUS_PENDING,
                'amount' => '10000.00', 'max_pending_amount' => '10000.00',
                'accounted_amount' => '0.00', 'source' => 'webhook',
                'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);

        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_PROCESSING, $refund->status);
        $this->assertSame('stale-claim-token', $refund->claim_token);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '980601')->firstOrFail();
        $this->assertSame('pending', $entry->status);
        $this->assertNull($entry->resolution);
    }

    // P1-3 variant: stale matched routing reroutes to entry owner.
    #[\PHPUnit\Framework\Attributes\Test]
    public function routing_stale_matched_reroutes_to_owner(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();
        $this->webhook(null, $payment, 980701, 15000, 'processed');
        $record = $this->flagged($payment)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertOk();
        // A different in-flight refund the stale routing chose by note.
        $otherId = $this->processingRefund($payment, $token, 10000, '980702');

        $service = app(RefundService::class);
        $method = new \ReflectionMethod($service, 'applyGatewayOutcome');
        $method->setAccessible(true);
        $method->invoke($service, Refund::find($otherId), [
            'outcome' => 'processed', 'amount_kobo' => 2000000,
            'reference' => '980701',
            'raw' => ['id' => 980701, 'amount' => 2000000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $otherId . ': parent request'],
        ], null, 'webhook');

        $entry = GatewayRefundEntry::where('gateway_entry_id', '980701')->firstOrFail();
        $this->assertSame('20000.00', (string) $entry->amount);
        $this->assertNotSame($otherId, (int) $entry->refund_id);
        $delta = $this->flagged($payment)->firstOrFail();
        $this->assertSame('5000.00', (string) $delta->amount);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($otherId)->status);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$delta->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($delta->id)->value('amount'),
            ])->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P2 variant: dismissed conflict sticky across refresh replays.
    #[\PHPUnit\Framework\Attributes\Test]
    public function conflict_dismissal_sticky_across_refresh(): void
    {
        [, , , , $admin] = $this->settleRefund(50000, 10000, 980901);
        [, $tokenB, , , $paymentB] = $this->makePaidPayment(50000);
        $refundB = $this->processingRefund($paymentB, $tokenB, 10000, null);
        $list = [
            ['id' => 980902, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundB . ': parent request'],
            ['id' => 980901, 'amount' => 1000000, 'status' => 'processed'],
        ];
        // One mutable fake: stacked Http::fake stubs match in
        // registration order, so re-faking would replay $list.
        $listItems = $list;
        Http::fake(function ($request) use (&$listItems) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? $listItems : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundB}/refresh")
            ->assertStatus(502);
        $conflict = $this->flagged($paymentB)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$conflict->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Foreign entry proven false.',
                'expected_amount' => (float) $conflict->fresh()->amount,
            ])->assertOk();

        // The first refresh stored the match's gateway reference, so
        // a plain refresh would single-fetch that entry and never
        // re-see the foreign list entry (the old leg was vacuous).
        // Force the refund LIST so the dismissed conflict is
        // genuinely replayed through analyze/extras.
        $this->assertSame(
            '980902',
            (string) Refund::find($refundB)->gateway_refund_reference,
        );
        $result = app(RefundService::class)->refresh(
            null, Refund::find($refundB), forceRefundList: true,
        );
        $this->assertNull($result['gateway_error']);
        $this->assertCount(0, $this->flagged($paymentB));
        $this->assertSame('resolved_dismissed', $conflict->fresh()->status);

        // A changed foreign amount in the forced list re-flags.
        $listItems[1]['amount'] = 1500000;
        $result = app(RefundService::class)->refresh(
            null, Refund::find($refundB), forceRefundList: true,
        );
        $this->assertNotNull($result['gateway_error']);
        $reflagged = $this->flagged($paymentB)->firstOrFail();
        $this->assertSame('15000.00', (string) $reflagged->amount);
        $this->assertStringContainsString(':conflict:', $reflagged->gateway_reference);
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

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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the per-entry gateway refund ledger P1s:
 *  1. a correction must not overwrite the duplicate component
 *  2. duplicate-entry amount changes update only that entry
 *  3. a resolved/dismissed duplicate landing processed supersedes
 *     the resolution and re-flags
 *  4. sibling list entries route to the sibling, never discarded
 *  5. a plain park always flags, so accept has a flagged-truth exit
 *     even after the cap moved
 *  6. accept settles processed entries only; a pending duplicate
 *     stays reserved/flagged (split accept)
 *  7. unmatched processed/pending signals create an entry + flag
 * P2: manual-confirm pin without a stored gateway amount, zero
 * correction accept/dismiss exits, short middle pagination page, reset
 * token invalidated on email-change onto an address, legacy backfill.
 * All gateway traffic is Http::fake'd; no real money moves.
 */
class GatewayRefundLedgerTest extends TestCase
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

    private function webhook(int $refundId, Payment $payment, int $entryId, int $amount, string $status): void
    {
        $this->postPaystackWebhook([
            'event' => 'refund.' . $status,
            'data' => [
                'id' => $entryId, 'amount' => $amount * 100, 'status' => $status,
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
    }

    // P1-1 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function correction_does_not_overwrite_duplicate_component(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 950001);

        // Duplicate processed 10k: total 30k.
        $this->webhook($refundId, $payment, 950002, 10000, 'processed');
        $this->assertSame('30000.00', (string) Refund::find($refundId)->gateway_amount);

        // Correction on the original entry 20k -> 25k: total is
        // 25k + 10k duplicate = 35k, never just the corrected 25k.
        $this->webhook($refundId, $payment, 950001, 25000, 'processed');
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isPostSettlementCorrection());
        $this->assertSame('35000.00', (string) $refund->gateway_amount);
        $this->assertSame('20000.00', (string) $refund->amount);

        $entries = GatewayRefundEntry::where('refund_id', $refundId)->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame('25000.00', (string) $entries[0]->amount);
        $this->assertSame('10000.00', (string) $entries[1]->amount);

        // Presenter exposes the composition.
        $this->withHeaders($admin)->getJson("/api/v1/admin/refunds/{$refundId}")
            ->assertOk()
            ->assertJsonPath('data.gateway_processed_total', '35000.00')
            ->assertJsonPath('data.gateway_accounted_total', '20000.00')
            ->assertJsonCount(2, 'data.gateway_entries');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '35000.00');
        $this->assertSame('15000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('35000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(
            3500000,
            (int) GatewayRefundEntry::where('refund_id', $refundId)
                ->get()->sum(fn ($e) => $e->accountedKobo()),
        );
    }

    // P1-2 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicate_amount_changes_update_only_the_duplicate_entry(): void
    {
        [$token, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 950101);

        // Duplicate pending 10k, then pending 15k: reservation is the
        // max pending figure; processed total stays 20k.
        $this->webhook($refundId, $payment, 950102, 10000, 'pending');
        $this->webhook($refundId, $payment, 950102, 15000, 'pending');
        $refund = Refund::find($refundId);
        $this->assertSame('20000.00', (string) $refund->amount);
        $this->assertSame(3500000, $refund->effectiveReservedKobo());
        $this->assertSame(
            '15000.00',
            (string) GatewayRefundEntry::where('gateway_entry_id', '950102')
                ->firstOrFail()->max_pending_amount,
        );
        // 35k reserved on 50k: a new 20k refund would over-claim.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 20000,
                'reason' => 'Would exceed with duplicate reserved.',
            ])->assertStatus(422);

        // Duplicate lands at 12k (not the pending max): total 32k.
        $this->webhook($refundId, $payment, 950102, 12000, 'processed');
        $this->assertSame('32000.00', (string) Refund::find($refundId)->gateway_amount);

        // Duplicate processed amount then changes to 15k: total 35k.
        $this->webhook($refundId, $payment, 950102, 15000, 'processed');
        $this->assertSame('35000.00', (string) Refund::find($refundId)->gateway_amount);
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->where('status', 'flagged')->firstOrFail();
        $this->assertSame('15000.00', (string) $record->amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '35000.00');
        $this->assertSame('15000.00', (string) $invoice->fresh()->paid_amount);
    }

    // P1-3 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function dismissed_duplicate_landing_processed_supersedes_and_reflags(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 950201);

        $this->webhook($refundId, $payment, 950202, 10000, 'pending');
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame(3000000, Refund::find($refundId)->effectiveReservedKobo());

        // Admin dismisses the pending duplicate with a reason: its
        // reservation is released.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
                'reason' => 'Gateway dashboard shows this duplicate was cancelled.',
            ])->assertOk()->assertJsonPath('data.status', 'resolved_dismissed');
        $this->assertSame(2000000, Refund::find($refundId)->effectiveReservedKobo());

        // The dismissed duplicate lands processed anyway: the
        // dismissal is superseded, the record re-flags, total 30k.
        $this->webhook($refundId, $payment, 950202, 10000, 'processed');
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isPostSettlementCorrection());
        $this->assertSame('30000.00', (string) $refund->gateway_amount);
        $this->assertSame('flagged', $record->fresh()->status);
        $this->assertNull(
            GatewayRefundEntry::where('gateway_entry_id', '950202')
                ->firstOrFail()->resolution,
        );

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '30000.00');
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);
    }

    // P1-4 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function sibling_list_entries_route_to_the_sibling_refund(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1,
            'approved_at' => now(),
            'gateway_refund_reference' => null,
        ]);
        $sibling = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 12000,
            'currency' => 'NGN', 'reason' => 'Sibling refund.',
            'status' => Refund::STATUS_PROCESSING, 'gateway' => 'paystack',
            'gateway_refund_reference' => '950302',
        ]);
        $admin = $this->adminHeaders();

        // List: our original pending, sibling original processed 12k,
        // and a sibling duplicate processed 5k naming the sibling.
        Http::fake(function ($request) use ($refundId, $sibling) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [
                ['id' => 950301, 'amount' => 2000000, 'status' => 'pending',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
                ['id' => 950302, 'amount' => 1200000, 'status' => 'processed',
                    'merchant_note' => 'Refund #' . $sibling->id . ': sibling'],
                ['id' => 950303, 'amount' => 500000, 'status' => 'processed',
                    'merchant_note' => 'Refund #' . $sibling->id . ': sibling'],
            ] : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });

        // Retry proof-of-absence walks the list and routes sibling
        // entries; the sibling discrepancy blocks re-issue.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);

        // Sibling money was applied to the sibling: original settled
        // 12k, duplicate flagged as a correction to the summed 17k,
        // not discarded.
        $sibling->refresh();
        $this->assertTrue($sibling->isPostSettlementCorrection());
        $this->assertSame('17000.00', (string) $sibling->gateway_amount);
        $this->assertSame(
            2,
            GatewayRefundEntry::where('refund_id', $sibling->id)
                ->where('status', 'processed')->count(),
        );
        $this->assertSame(
            'flagged',
            PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
                ->firstOrFail()->status,
        );

        // Accepting the sibling accounts 17k exactly once.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$sibling->id}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '17000.00');
        $this->assertSame('33000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('17000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P1-5 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function plain_park_always_flags_and_accept_survives_cap_moving(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $otherId = $this->requestRefund($token, $payment->id, 30000);
        $admin = $this->adminHeaders();

        // The other refund settles 30k first: the cap has moved.
        // Gateway then processes this refund at 25k (not 20k): plain
        // park at a total past the payment amount, always flagged.
        Http::fake(function ($request) {
            $data = ((int) $request['amount'] === 3000000)
                ? ['id' => 950402, 'amount' => 3000000, 'status' => 'processed']
                : ['id' => 950401, 'amount' => 2500000, 'status' => 'processed'];

            return Http::response(['status' => true, 'data' => $data], 200);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$otherId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());
        $record = PaymentReconciliation::where('refund_id', $refundId)
            ->where('status', 'flagged')->firstOrFail();
        $this->assertSame('refund_amount_correction', $record->reason);

        // Accept follows the flagged gateway truth (25k already
        // left) instead of stranding on the moved cap.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '25000.00');
        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('55000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);
    }

    // P1-6 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function accept_settles_processed_only_pending_duplicate_stays_flagged(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 950501, 'amount' => 2000000, 'status' => 'pending'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');

        // Pending duplicate 10k, then the original lands at 20k.
        $this->webhook($refundId, $payment, 950502, 10000, 'pending');
        $this->webhook($refundId, $payment, 950501, 20000, 'processed');
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('20000.00', (string) $refund->gateway_amount);
        $this->assertSame(3000000, $refund->effectiveReservedKobo());

        // Split accept: settles the processed 20k only; the pending
        // duplicate stays flagged and reserved (never settled
        // pre-confirmation, never over-accounted).
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '20000.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame(3000000, Refund::find($refundId)->effectiveReservedKobo());
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 25000,
                'reason' => 'Would exceed with pending duplicate reserved.',
            ])->assertStatus(422);

        // The duplicate then lands: correction to 30k, accept adjusts.
        $this->webhook($refundId, $payment, 950502, 10000, 'processed');
        $this->assertTrue(Refund::find($refundId)->isPostSettlementCorrection());
        $this->assertSame('30000.00', (string) Refund::find($refundId)->gateway_amount);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '30000.00');
        $this->assertSame('20000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);
    }

    // P1-7 ------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function unmatched_processed_and_pending_signals_create_entry_and_flag(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        // Pending unmatched signal, then it lands processed at a
        // different amount: one entry, updated, flagged throughout.
        foreach ([['pending', 10000], ['processed', 12000]] as [$status, $amount]) {
            $this->postPaystackWebhook([
                'event' => 'refund.' . $status,
                'data' => [
                    'id' => 950601, 'amount' => $amount * 100, 'status' => $status,
                    'transaction' => ['reference' => $payment->gateway_reference],
                ],
            ])->assertOk();
        }

        $entry = GatewayRefundEntry::where('gateway_entry_id', '950601')->firstOrFail();
        $this->assertNull($entry->refund_id);
        $this->assertSame($payment->id, $entry->payment_id);
        $this->assertSame('unmatched', $entry->kind);
        $this->assertSame('processed', $entry->status);
        $this->assertSame('12000.00', (string) $entry->amount);

        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertNull($record->refund_id);
        $this->assertSame('12000.00', (string) $record->amount);

        // It blocks new refunds until accounted.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 10000,
                'reason' => 'Blocked by unmatched gateway refund.',
            ])->assertStatus(422);

        // Adjust accounts it and attaches the entry, accounted.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Gateway confirms refund paid out.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'resolved_adjusted')
            ->assertJsonPath('data.refund.amount', '12000.00');
        $entry->refresh();
        $this->assertNotNull($entry->refund_id);
        $this->assertSame('12000.00', (string) $entry->accounted_amount);
        $this->assertSame('38000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('12000.00', (string) $payment->fresh()->refunded_amount);
    }

    // P2: manual pin / zero correction --------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function manual_confirm_without_gateway_amount_is_pinned_to_refund_amount(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null, 'gateway_amount' => null,
        ]);
        $admin = $this->adminHeaders();

        // No stored gateway amount: a manual figure above the refund
        // amount is refused even with proof.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard refund 123',
                'gateway_amount' => 25000,
            ])->assertStatus(422);
        $this->assertSame('processing', Refund::find($refundId)->status);

        // At or below the refund amount with proof: settles, with a
        // manual ledger entry accounted.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard refund 123',
                'gateway_amount' => 15000,
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00');
        $entry = GatewayRefundEntry::where('refund_id', $refundId)->firstOrFail();
        $this->assertSame('manual', $entry->source);
        $this->assertSame('15000.00', (string) $entry->accounted_amount);
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zero_correction_acceptable_and_dismissable_with_proof(): void
    {
        [, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 950701);

        $this->webhook($refundId, $payment, 950701, 0, 'processed');
        $this->assertTrue(Refund::find($refundId)->isPostSettlementCorrection());
        $this->assertSame('0.00', (string) Refund::find($refundId)->gateway_amount);

        // Accepting the zero total reverses accounting truthfully.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '0.00');
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('0.00', (string) $payment->fresh()->refunded_amount);
        $this->assertFalse(Refund::find($refundId)->isPostSettlementCorrection());

    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zero_correction_dismissable_with_proof(): void
    {
        // Alternative exit: dismiss with proof the zero figure was a
        // reporting error; settled accounting stands.
        [, $invoice, $payment, $refundId, $admin] = $this->settleRefund(50000, 20000, 950702);
        $this->webhook($refundId, $payment, 950702, 0, 'processed');
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
                'proof_confirmed' => true,
                'proof_reference' => 'Gateway dashboard: zero figure was a reporting error',
            ])->assertOk()->assertJsonPath('data.amount', '20000.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertFalse(Refund::find($refundId)->isPostSettlementCorrection());
    }

    // P2: pagination ---------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function proof_of_absence_walks_past_a_short_middle_page(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_FAILED, 'attempts' => 1,
        ]);
        $admin = $this->adminHeaders();

        $posts = 0;
        $pages = [
            1 => [
                ['id' => 950801, 'amount' => 100000, 'status' => 'failed'],
                ['id' => 950802, 'amount' => 100000, 'status' => 'failed'],
            ],
            // Short middle page: the walk must not end here.
            2 => [
                ['id' => 950803, 'amount' => 100000, 'status' => 'failed'],
            ],
            3 => [
                ['id' => 950804, 'amount' => 1200000, 'status' => 'processed'],
                ['id' => 950805, 'amount' => 100000, 'status' => 'failed'],
            ],
        ];
        Http::fake(function ($request) use (&$posts, $pages) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response(['status' => true, 'data' => [
                    'id' => 950806, 'amount' => $request['amount'], 'status' => 'pending',
                ]], 200);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $page = (int) ($query['page'] ?? 1);

            return Http::response([
                'status' => true,
                'data' => $pages[$page] ?? [],
                'meta' => ['pageCount' => 2, 'perPage' => 100],
            ], 200);
        });

        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);
        $entry = GatewayRefundEntry::where('gateway_entry_id', '950804')->firstOrFail();
        $this->assertSame('unmatched', $entry->kind);
        $this->assertSame(
            'flagged',
            PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
                ->firstOrFail()->status,
        );
    }

    // P2: reset token on email-change onto an address ------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function reset_token_is_invalidated_on_email_change_onto_the_address(): void
    {
        $user = User::factory()->create([
            'role' => 'parent', 'email' => 'old-address@example.com',
        ]);
        // Tokens issued to the target address (prior holder) and to
        // the user's current address.
        foreach (['target@example.com', 'old-address@example.com'] as $email) {
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $email],
                ['token' => hash('sha256', 'reset-' . $email),
                    'expires_at' => now()->addHour(), 'created_at' => now()],
            );
            DB::table('email_verification_tokens')->updateOrInsert(
                ['email' => $email],
                ['token' => hash('sha256', 'verify-' . $email),
                    'expires_at' => now()->addDay(), 'created_at' => now()],
            );
        }

        $user->update(['email' => 'target@example.com']);

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertSame(0, DB::table('email_verification_tokens')->count());
    }

    // Backfill / legacy -------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Test]
    public function migration_backfills_legacy_refunds_and_is_idempotent(): void
    {
        [, , , , $payment] = $this->makePaidPayment(50000);

        // Legacy settled refund whose scalar total folds in a
        // duplicate component, plus its duplicate record.
        $settled = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 20000,
            'currency' => 'NGN', 'reason' => 'Legacy settled.',
            'status' => Refund::STATUS_PROCESSED, 'gateway' => 'paystack',
            'gateway_refund_reference' => '950901', 'gateway_amount' => 30000,
            'gateway_processed_confirmed_at' => now(), 'processed_at' => now(),
        ]);
        PaymentReconciliation::create([
            'gateway' => 'paystack', 'gateway_reference' => '950902',
            'payment_id' => $payment->id, 'refund_id' => $settled->id,
            'amount' => 10000, 'currency' => 'NGN', 'status' => 'flagged',
            'reason' => 'duplicate_gateway_refund',
            'payload' => ['gateway_status' => 'processed'],
        ]);
        // Legacy parked refund.
        $parked = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 20000,
            'currency' => 'NGN', 'reason' => 'Legacy parked.',
            'status' => Refund::STATUS_PROCESSING, 'gateway' => 'paystack',
            'gateway_refund_reference' => '950903', 'gateway_amount' => 15000,
            'gateway_processed_confirmed_at' => now(),
        ]);

        GatewayRefundEntry::query()->delete();
        $migration = require database_path(
            'migrations/0001_01_01_000092_gateway_refund_entries_ledger.php'
        );
        $migration->up();
        $countAfterFirst = GatewayRefundEntry::count();
        $migration->up();
        $this->assertSame($countAfterFirst, GatewayRefundEntry::count());

        $entries = GatewayRefundEntry::where('refund_id', $settled->id)->get();
        $this->assertCount(2, $entries);
        $original = $entries->firstWhere('kind', 'original');
        $duplicate = $entries->firstWhere('kind', 'duplicate');
        // Original reduced by the duplicate component: 20k + 10k = 30k.
        $this->assertSame('20000.00', (string) $original->amount);
        $this->assertSame('20000.00', (string) $original->accounted_amount);
        $this->assertSame('10000.00', (string) $duplicate->amount);
        $this->assertSame('0.00', (string) $duplicate->accounted_amount);

        $parkedEntry = GatewayRefundEntry::where('refund_id', $parked->id)
            ->firstOrFail();
        $this->assertSame('processed', $parkedEntry->status);
        $this->assertSame('15000.00', (string) $parkedEntry->amount);
        $this->assertTrue($parked->fresh()->isParkedMismatch());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function legacy_seeded_parked_refund_accepts_through_the_ledger(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        // Legacy fixture shape: scalar gateway_amount + stored
        // processed response, no ledger rows.
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING,
            'gateway_amount' => 15000,
            'gateway_refund_reference' => '951001',
            'gateway_response' => ['id' => 951001, 'amount' => 1500000, 'status' => 'processed'],
            'attempts' => 1,
        ]);
        $this->assertSame(0, GatewayRefundEntry::count());

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00');
        $entry = GatewayRefundEntry::where('refund_id', $refundId)->firstOrFail();
        $this->assertSame('15000.00', (string) $entry->amount);
        $this->assertSame('15000.00', (string) $entry->accounted_amount);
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

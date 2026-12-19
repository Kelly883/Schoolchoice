<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the adjacent remediation P1s + cheap P2s:
 *  A. pending amount reservation is the MAX pending amount seen
 *  B. mark_failed needs a proof_reference; a processed signal
 *     supersedes marked-failed into a resolvable park; manual
 *     confirmation is pinned to the gateway amount and blocked
 *     during a live issuance claim
 *  C. post-settlement processed corrections flag + block + adjust
 *  D. duplicate/unclaimed processed gateway entries flag as
 *     reconciliation records, never discarded as a match tie
 *  P2. token invalidation on delete/rehire/disable, array-email
 *     422s, proof-of-absence pagination distrusting page size,
 *     retry-from-failed proof-of-absence, rehire only for orphaned
 *     disabled teacher accounts, mail-limiter plus/dot buckets
 * All gateway traffic is Http::fake'd; no real charges/refunds/mail.
 */
class AdjacentRemediationTest extends TestCase
{
    // ------------------------------------------------------------------
    // A. Pending max reservation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function pending_reservation_is_max_seen_and_blocks_overclaim(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 920001, 'amount' => 1500000, 'status' => 'pending'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.pending_amount_mismatch', true);
        $this->assertSame('15000.00', (string) Refund::find($refundId)->gateway_amount);

        // Pending correction up to 45k raises the reservation.
        $this->postPaystackWebhook([
            'event' => 'refund.pending',
            'data' => [
                'id' => 920001, 'amount' => 4500000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertSame('45000.00', (string) Refund::find($refundId)->gateway_amount);

        // A later smaller pending signal never lowers it.
        $this->postPaystackWebhook([
            'event' => 'refund.pending',
            'data' => [
                'id' => 920001, 'amount' => 1000000, 'status' => 'pending',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertSame('45000.00', (string) Refund::find($refundId)->gateway_amount);

        // 45k reserved on a 50k payment: the probe's new 30k refund
        // (which would have taken total out to 75k) is refused.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 30000,
                'reason' => 'Would exceed with pending max reserved.',
            ])->assertStatus(422);

        // The 45k then lands: parks, admin accepts, total out 45k.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 920001, 'amount' => 4500000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '45000.00');
        $this->assertSame('5000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('45000.00', (string) $payment->fresh()->refunded_amount);
    }

    // ------------------------------------------------------------------
    // B. mark_failed proof + processed supersedes; manual pin/claim
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function mark_failed_needs_proof_reference_and_processed_supersedes_it(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 920101, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());

        // Boolean-only mark_failed is refused.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed', 'proof_confirmed' => true,
            ])->assertStatus(422);
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());

        // With a proof reference it marks failed and releases the cap.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed', 'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard: no refund paid out',
            ])->assertOk()->assertJsonPath('data.status', 'failed');
        $otherId = $this->requestRefund($token, $payment->id, 50000);

        // The gateway then processes the marked-failed refund anyway:
        // it supersedes into a resolvable park, cap re-reserved,
        // flagged — never permanently stuck in failed.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 920101, 'amount' => 1500000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_PROCESSING, $refund->status);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('15000.00', (string) $refund->gateway_amount);
        $this->assertNull($refund->resolution);
        $record = PaymentReconciliation::where('reason', 'processed_after_failed')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame($refundId, $record->refund_id);

        // Admin exit: accept settles at gateway truth even though the
        // other requested refund had re-claimed the cap.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00');
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);

        // The other 50k request can no longer be approved (cap), and
        // rejecting it is the clean exit.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$otherId}/approve")
            ->assertStatus(422);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$otherId}/reject", [
            'reason' => 'Superseded by the processed gateway refund.',
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function manual_confirm_is_pinned_to_gateway_amount_and_blocked_during_live_claim(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        // No-id in-flight with a known gateway amount of 15k.
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null, 'gateway_amount' => 15000,
        ]);

        // A different manual figure is refused (pinned).
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard refund 920201',
                'gateway_amount' => 20000,
            ])->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($refundId)->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard refund 920201',
                'gateway_amount' => 15000,
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00');
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        // Live issuance claim: manual confirm and mark_failed blocked.
        [, $token2, , , $payment2] = $this->makePaidPayment(50000);
        $refund2Id = $this->requestRefund($token2, $payment2->id, 20000);
        Refund::whereKey($refund2Id)->update([
            'status' => Refund::STATUS_PROCESSING, 'attempts' => 1,
            'gateway_refund_reference' => null,
            'claim_token' => (string) Str::uuid(),
            'claim_claimed_at' => now(),
        ]);
        foreach (['manual_confirm_processed', 'mark_failed'] as $action) {
            $this->withHeaders($admin)
                ->postJson("/api/v1/admin/refunds/{$refund2Id}/resolve-mismatch", [
                    'action' => $action,
                    'proof_confirmed' => true,
                    'proof_reference' => 'Paystack dashboard refund 920202',
                ])->assertStatus(409);
        }
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($refund2Id)->status);

        // Once the claim is stale, manual confirmation is the exit.
        Refund::whereKey($refund2Id)->update([
            'claim_claimed_at' => now()->subMinutes(30),
        ]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refund2Id}/resolve-mismatch", [
                'action' => 'manual_confirm_processed',
                'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard refund 920202',
            ])->assertOk()->assertJsonPath('data.status', 'processed');
    }

    // ------------------------------------------------------------------
    // C. Post-settlement corrections
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function post_settlement_correction_flags_blocks_and_adjusts(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 920301, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '15000.00');
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        // A new 35k request fits the accounted cap for now.
        $otherId = $this->requestRefund($token, $payment->id, 35000);

        // Gateway corrects the settled refund to 25k: flagged, not
        // dropped; accounted stays 15k until an admin resolves.
        $correction = [
            'event' => 'refund.processed',
            'data' => [
                'id' => 920301, 'amount' => 2500000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ];
        $this->postPaystackWebhook($correction)->assertOk();
        $this->postPaystackWebhook($correction)->assertOk(); // replay dedupes

        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_PROCESSED, $refund->status);
        $this->assertTrue($refund->isPostSettlementCorrection());
        $this->assertSame('15000.00', (string) $refund->amount);
        $this->assertSame('25000.00', (string) $refund->gateway_amount);
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
        // The plain park flagged its own record (closed on accept);
        // the correction flags a second, live one.
        $record = PaymentReconciliation::where('reason', 'refund_amount_correction')
            ->where('status', 'flagged')->firstOrFail();
        $this->assertSame('10000.00', (string) $record->amount);
        $this->assertSame(2, PaymentReconciliation::count());

        // Further refunds block: approving the 35k (25k + 35k = 60k
        // on a 50k payment in the probe) and new requests both refuse.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$otherId}/approve")
            ->assertStatus(422);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 1000,
                'reason' => 'Blocked by correction.',
            ])->assertStatus(422);

        // Accept adjusts accounting by the 10k delta only.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '25000.00')
            ->assertJsonPath('data.amount_mismatch', false);
        $this->assertSame('25000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('25000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);

        // The 35k request now exceeds the true cap; 25k remains.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$otherId}/approve")
            ->assertStatus(422);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$otherId}/reject", [
            'reason' => 'Exceeds refundable balance after correction.',
        ])->assertOk();
        $this->requestRefund($token, $payment->id, 25000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function normal_processed_correction_and_downward_correction_adjust(): void
    {
        [, $token, , $invoice, $payment, $receipt] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        // Normal processed refund of 15k, corrected to 40k.
        $refundId = $this->requestRefund($token, $payment->id, 15000);
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 920311, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');

        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 920311, 'amount' => 4000000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertTrue(Refund::find($refundId)->isPostSettlementCorrection());

        // The probe's new 35k refund (40k + 35k = 75k) is refused.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 35000,
                'reason' => 'Would exceed after correction.',
            ])->assertStatus(422);

        // Dismissing with proof is also an admin exit; an identical
        // replay stays dismissed, then a fresh correction (amount
        // change) re-flags and accept adjusts to truth.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
                'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard: correction was a reporting error',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00');
        $this->assertFalse(Refund::find($refundId)->isPostSettlementCorrection());

        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 920311, 'amount' => 4000000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertFalse(Refund::find($refundId)->isPostSettlementCorrection());
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 920311, 'amount' => 4100000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();
        $this->assertTrue(Refund::find($refundId)->isPostSettlementCorrection());
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '41000.00');
        $this->assertSame('9000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('41000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertNull($receipt->fresh()->voided_at);
    }

    // ------------------------------------------------------------------
    // D. Duplicate / unclaimed processed entries
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicate_processed_entries_in_list_park_at_summed_total(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);
        $admin = $this->adminHeaders();

        Http::fake(function ($request) use ($refundId) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [
                ['id' => 920401, 'amount' => 1500000, 'status' => 'processed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
                ['id' => 920402, 'amount' => 2500000, 'status' => 'processed',
                    'merchant_note' => 'Refund #' . $refundId . ': parent request'],
            ] : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });

        // 15k + 25k = 40k out: parks at the summed total, duplicate
        // flagged — never 15k accounted with 25k discarded.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502)
            ->assertJsonPath('data.amount_mismatch', true)
            ->assertJsonPath('data.gateway_amount', '40000.00');
        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $record = PaymentReconciliation::where('reason', 'duplicate_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame('25000.00', (string) $record->amount);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '40000.00');
        $this->assertSame('10000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('40000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame('resolved_adjusted', $record->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicate_processed_webhook_after_settlement_flags_total(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 15000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 920411, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');

        $duplicate = [
            'event' => 'refund.processed',
            'data' => [
                'id' => 920412, 'amount' => 2500000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ];
        $this->postPaystackWebhook($duplicate)->assertOk();
        $this->postPaystackWebhook($duplicate)->assertOk(); // replay: no double-add

        $refund = Refund::find($refundId);
        $this->assertTrue($refund->isPostSettlementCorrection());
        $this->assertSame('40000.00', (string) $refund->gateway_amount);
        $this->assertSame('15000.00', (string) $refund->amount);
        $this->assertSame(1, PaymentReconciliation::where(
            'reason', 'duplicate_gateway_refund'
        )->count());

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.amount', '40000.00');
        $this->assertSame('10000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('40000.00', (string) $payment->fresh()->refunded_amount);

        // Replay after resolution still does not re-add.
        $this->postPaystackWebhook($duplicate)->assertOk();
        $this->assertSame('40000.00', (string) Refund::find($refundId)->amount);
        $this->assertFalse(Refund::find($refundId)->isPostSettlementCorrection());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicate_pending_entry_replay_failure_and_landing_are_accounted_once(): void
    {
        $admin = $this->adminHeaders();
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 940001, 'amount' => 2000000, 'status' => 'pending'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $webhook = fn (int $id, int $kobo, string $status) => $this->postPaystackWebhook([
            'event' => 'refund.' . $status,
            'data' => [
                'id' => $id, 'amount' => $kobo, 'status' => $status,
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();

        // Duplicate pending entry flags and raises exposure to 45k;
        // its replay must not raise it again.
        $webhook(940002, 2500000, 'pending');
        $webhook(940002, 2500000, 'pending');
        $refund = Refund::findOrFail($refundId);
        $this->assertSame('45000.00', (string) $refund->gateway_amount);
        $this->assertSame(1, PaymentReconciliation::where(
            'reason', 'duplicate_gateway_refund',
        )->count());

        // The duplicate entry failing closes its record and drops
        // exposure back to the original 20k without failing it.
        $webhook(940002, 2500000, 'failed');
        $refund->refresh();
        $this->assertSame('processing', $refund->status);
        $this->assertNull($refund->gateway_amount);
        $this->assertSame('resolved_dismissed', PaymentReconciliation::where(
            'reason', 'duplicate_gateway_refund',
        )->firstOrFail()->status);

        // A second duplicate pending entry, then the original lands:
        // the refund parks at the PROCESSED total (20k) — the pending
        // duplicate reserves and flags on top but is not in the
        // accept-able total. The duplicate then processes and
        // accepting accounts 45k exactly once, closing its record.
        $webhook(940003, 2500000, 'pending');
        $webhook(940001, 2000000, 'processed');
        $refund->refresh();
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('20000.00', (string) $refund->gateway_amount);
        $webhook(940003, 2500000, 'processed');
        $refund->refresh();
        $this->assertSame('45000.00', (string) $refund->gateway_amount);
        $this->withHeaders($admin)->postJson(
            "/api/v1/admin/refunds/{$refundId}/resolve-mismatch",
            ['action' => 'accept_gateway_amount'],
        )->assertOk()->assertJsonPath('data.amount', '45000.00');
        $this->assertSame('45000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(0, PaymentReconciliation::where('status', 'flagged')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unclaimed_processed_entry_flags_record_and_adjust_accounts_it(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);
        $admin = $this->adminHeaders();

        $posts = 0;
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response(['status' => true, 'data' => [
                    'id' => 920422, 'amount' => $request['amount'], 'status' => 'pending',
                ]], 200);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1')
                ? [['id' => 920421, 'amount' => 1200000, 'status' => 'processed']]
                : [];

            return Http::response(['status' => true, 'data' => $data,
                'meta' => ['pageCount' => 1]], 200);
        });

        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);
        $record = PaymentReconciliation::where('reason', 'unclaimed_gateway_refund')
            ->firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame('12000.00', (string) $record->amount);
        $this->assertNull($record->refund_id);

        // Credit/refund actions are refused for refund-out records.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Wrong direction.',
            ])->assertStatus(422);

        // Adjust accounts the 12k as processed gateway truth.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'adjust', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Gateway confirms refund paid out.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'resolved_adjusted')
            ->assertJsonPath('data.refund.amount', '12000.00')
            ->assertJsonPath('data.refund.status', 'processed');
        $this->assertSame('38000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('12000.00', (string) $payment->fresh()->refunded_amount);

        // Now the original retry proves absence (entry claimed by the
        // adjustment refund) and issues exactly once.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $this->assertSame(1, $posts);
    }

    // ------------------------------------------------------------------
    // P2: pagination + retry proof
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function proof_of_absence_distrusts_gateway_page_size_and_page_count(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_FAILED, 'attempts' => 1,
        ]);
        $admin = $this->adminHeaders();

        $posts = 0;
        $pages = [
            // Gateway caps pages at 2 and lies pageCount=1.
            1 => [
                ['id' => 920501, 'amount' => 100000, 'status' => 'failed'],
                ['id' => 920502, 'amount' => 100000, 'status' => 'failed'],
            ],
            2 => [
                ['id' => 920503, 'amount' => 1200000, 'status' => 'processed'],
                ['id' => 920504, 'amount' => 100000, 'status' => 'failed'],
            ],
            3 => [],
        ];
        Http::fake(function ($request) use (&$posts, $pages) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response(['status' => true, 'data' => [
                    'id' => 920505, 'amount' => $request['amount'], 'status' => 'pending',
                ]], 200);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $page = (int) ($query['page'] ?? 1);

            return Http::response([
                'status' => true,
                'data' => $pages[$page] ?? [],
                'meta' => ['pageCount' => 1, 'perPage' => 100],
            ], 200);
        });

        // The blocker on page 2 is found despite the short first page
        // and the lying pageCount: retry blocked, no POST, flagged.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);
        $this->assertSame(1, PaymentReconciliation::where(
            'reason', 'unclaimed_gateway_refund'
        )->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function repeated_refund_list_page_is_not_proof_of_absence(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_FAILED, 'attempts' => 1,
        ]);

        $posts = 0;
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts++;
            }

            // Same page whatever `page` says: pagination not advancing.
            return Http::response(['status' => true, 'data' => [
                ['id' => 920511, 'amount' => 100000, 'status' => 'failed'],
            ], 'meta' => ['pageCount' => 1]], 200);
        });

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function retry_from_failed_runs_proof_but_definitive_refusal_does_not(): void
    {
        $admin = $this->adminHeaders();

        // Gateway-reported failure: proof list must clear first.
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_FAILED, 'attempts' => 1,
            'gateway_refund_reference' => '920601',
            'failure_reason' => 'The gateway reported this refund as failed.',
        ]);
        $gets = 0;
        $posts = 0;
        $listData = [['id' => 920602, 'amount' => 1200000, 'status' => 'processed']];
        Http::fake(function ($request) use (&$gets, &$posts, &$listData) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response(['status' => true, 'data' => [
                    'id' => 920603, 'amount' => $request['amount'], 'status' => 'pending',
                ]], 200);
            }
            $gets++;
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return Http::response(['status' => true,
                'data' => (($query['page'] ?? '1') === '1') ? $listData : [],
                'meta' => ['pageCount' => 1]], 200);
        });

        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(0, $posts);
        $this->assertGreaterThan(0, $gets);

        // List now shows only our failed entry: retry issues once.
        $listData = [['id' => 920601, 'amount' => 2000000, 'status' => 'failed',
            'merchant_note' => 'Refund #' . $refundId . ': parent request']];
        // Dismiss the unclaimed record from the first attempt.
        PaymentReconciliation::where('status', 'flagged')
            ->update(['status' => 'resolved_dismissed', 'resolved_at' => now()]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $this->assertSame(1, $posts);

    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function retry_after_definitive_refusal_needs_no_proof_list(): void
    {
        $admin = $this->adminHeaders();
        [, $token2, , , $payment2] = $this->makePaidPayment(50000);
        $refund2Id = $this->requestRefund($token2, $payment2->id, 10000);
        $gets2 = 0;
        $posts2 = 0;
        Http::fake(function ($request) use (&$gets2, &$posts2) {
            if ($request->method() === 'GET') {
                $gets2++;

                return Http::response(['status' => true, 'data' => [],
                    'meta' => ['pageCount' => 1]], 200);
            }
            $posts2++;
            if ($posts2 === 1) {
                return Http::response(
                    ['status' => false, 'message' => 'Refund amount exceeds transaction amount'],
                    400,
                );
            }

            return Http::response(['status' => true, 'data' => [
                'id' => 920604, 'amount' => 1000000, 'status' => 'processed',
            ]], 200);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refund2Id}/approve")
            ->assertStatus(502)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.resolution', 'gateway_refused');
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refund2Id}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $this->assertSame(0, $gets2);
        $this->assertSame(2, $posts2);
    }

    // ------------------------------------------------------------------
    // P2: tokens, array email, mail bucket, rehire narrowing
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function tokens_are_invalidated_on_disable_delete_and_rehire(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $adminHeaders = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Disable kills outstanding reset + verify tokens, and
        // re-enabling does not resurrect them.
        $user = User::factory()->create([
            'email' => 'disable-tokens@example.com', 'role' => 'parent',
            'email_verified_at' => null,
        ]);
        $this->seedAuthTokens($user->email, 'reset-token-plain', 'verify-token-plain');
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/disable")->assertOk();
        $this->assertSame(0, DB::table('password_reset_tokens')
            ->where('email', $user->email)->count());
        $this->assertSame(0, DB::table('email_verification_tokens')
            ->where('email', $user->email)->count());
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/enable")->assertOk();
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $user->email, 'token' => 'reset-token-plain',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422);
        $this->postJson('/api/v1/auth/email/verify', [
            'email' => $user->email, 'token' => 'verify-token-plain',
        ])->assertStatus(422);

        // Hard delete kills tokens; a new account with the same
        // email cannot be reset with the deleted account's link.
        $gone = User::factory()->create([
            'email' => 'gone@example.com', 'role' => 'parent',
        ]);
        $this->seedAuthTokens($gone->email, 'gone-reset-token', 'gone-verify-token');
        $gone->delete();
        $this->assertSame(0, DB::table('password_reset_tokens')
            ->where('email', 'gone@example.com')->count());
        $this->postJson('/api/v1/auth/register', [
            'name' => 'New Owner', 'email' => 'gone@example.com',
            'password' => 'password1234',
            'password_confirmation' => 'password1234',
        ])->assertCreated();
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'gone@example.com', 'token' => 'gone-reset-token',
            'password' => 'attacker-password-1',
            'password_confirmation' => 'attacker-password-1',
        ])->assertStatus(422);

        // Teacher delete + rehire kill tokens from the previous
        // employment.
        $created = $this->withHeaders($adminHeaders)->postJson('/api/v1/admin/teachers', [
            'name' => 'Token Teacher', 'email' => 'token-teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertCreated();
        $teacherId = $created->json('data.id');
        $this->seedAuthTokens('token-teacher@example.com', 'teacher-reset', 'teacher-verify');
        $this->withHeaders($adminHeaders)
            ->deleteJson("/api/v1/admin/teachers/{$teacherId}")->assertOk();
        $this->assertSame(0, DB::table('password_reset_tokens')
            ->where('email', 'token-teacher@example.com')->count());

        $this->seedAuthTokens('token-teacher@example.com', 'teacher-reset-2', 'teacher-verify-2');
        $this->withHeaders($adminHeaders)->postJson('/api/v1/admin/teachers', [
            'name' => 'Token Teacher', 'email' => 'token-teacher@example.com',
            'password' => 'teacher-password-2',
        ])->assertCreated();
        $this->assertSame(0, DB::table('password_reset_tokens')
            ->where('email', 'token-teacher@example.com')->count());
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'token-teacher@example.com', 'token' => 'teacher-reset-2',
            'password' => 'attacker-password-1',
            'password_confirmation' => 'attacker-password-1',
        ])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function array_typed_email_is_422_not_500_on_auth_endpoints(): void
    {
        $payloads = [
            '/api/v1/auth/login' => ['email' => ['a@example.com'], 'password' => 'password1234'],
            '/api/v1/auth/register' => [
                'name' => 'Array Email', 'email' => ['a@example.com'],
                'password' => 'password1234',
                'password_confirmation' => 'password1234',
            ],
            '/api/v1/auth/email/verify' => ['email' => ['a@example.com'], 'token' => 'x'],
            '/api/v1/auth/email/resend' => ['email' => ['a@example.com']],
            '/api/v1/auth/password/forgot' => ['email' => ['a@example.com']],
            '/api/v1/auth/password/reset' => [
                'email' => ['a@example.com'], 'token' => 'x',
                'password' => 'password1234',
                'password_confirmation' => 'password1234',
            ],
        ];
        foreach ($payloads as $path => $payload) {
            $this->postJson($path, $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors('email');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function mail_limiter_bucket_normalizes_plus_and_gmail_dots(): void
    {
        $addresses = [
            'victim@gmail.com',
            'victim+1@gmail.com',
            'v.i.c.t.i.m@gmail.com',
            'victim@googlemail.com',
            'victim+2@googlemail.com',
        ];
        $statuses = [];
        foreach ($addresses as $i => $email) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => '203.0.113.' . (10 + $i)])
                ->postJson('/api/v1/auth/password/forgot', ['email' => $email])
                ->status();
        }
        // Sixth mail to the same mailbox, yet another spelling/IP:
        // the shared per-email bucket (5/min) refuses it.
        $statuses[] = $this
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/v1/auth/email/resend', ['email' => 'v.i.c.t.i.m+3@gmail.com'])
            ->status();

        $this->assertSame([200, 200, 200, 200, 200, 429], $statuses);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function rehire_only_for_orphaned_disabled_teacher_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Active teacher-role account with no profile is a live
        // account, not a deleted-teacher orphan: no conversion, no
        // password reset.
        $live = User::factory()->create([
            'email' => 'live-teacher@example.com', 'role' => 'teacher',
            'status' => 'active',
            'password' => 'live-teacher-password',
        ]);
        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Hijack Attempt', 'email' => 'live-teacher@example.com',
            'password' => 'attacker-password-1',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame(0, Teacher::where('user_id', $live->id)->count());
        $this->postJson('/api/v1/auth/login', [
            'email' => 'live-teacher@example.com',
            'password' => 'live-teacher-password',
        ])->assertOk();

        // Disabled orphan (the delete state) still rehires.
        $live->update(['status' => 'disabled']);
        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Rehired', 'email' => 'live-teacher@example.com',
            'password' => 'rehired-password-1',
        ])->assertCreated()->assertJsonPath('data.user_status', 'active');
        $this->assertSame(1, Teacher::where('user_id', $live->id)->count());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function seedAuthTokens(string $email, string $reset, string $verify): void
    {
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => hash('sha256', $reset),
                'expires_at' => now()->addHour(),
                'created_at' => now(),
            ],
        );
        DB::table('email_verification_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => hash('sha256', $verify),
                'expires_at' => now()->addDay(),
                'created_at' => now(),
            ],
        );
    }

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

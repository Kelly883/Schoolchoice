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
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the money fix round (re-audit P1s):
 * credited-amount accounting, refund issuance CAS, parked mismatch,
 * proof-of-absence, reconciliation resolution, idempotency amount
 * immutability, reservation clock / replay-after-partial.
 * All gateway traffic is Http::fake'd; no real charges or refunds.
 */
class MoneyFixRoundTest extends TestCase
{
    // ------------------------------------------------------------------
    // 1. Excess-refund accounting
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function excess_checkout_refunded_fully_leaves_paid_invoice_paid(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(50000);
        $first = $this->makePendingPayment($user, $invoice, 50000);
        $second = $this->makePendingPayment($user, $invoice, 50000);

        foreach ([$first, $second] as $payment) {
            $this->postPaystackWebhook([
                'event' => 'charge.success',
                'data' => [
                    'reference' => $payment->gateway_reference,
                    'amount' => 5000000,
                    'currency' => 'NGN',
                    'status' => 'success',
                ],
            ])->assertOk();
        }

        $this->assertSame('50000.00', (string) $first->fresh()->credited_amount);
        $this->assertSame('0.00', (string) $second->fresh()->credited_amount);
        $this->assertSame('50000.00', (string) $second->fresh()->overpayment_amount);

        // Auto-created excess refund, approved and processed at gateway.
        $refund = Refund::where('payment_id', $second->id)->firstOrFail();
        $this->fakePaystackRefund('processed', 880001);
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refund->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.credited_amount', '0.00');

        // The probe: refunding pure excess must not reopen the invoice.
        $invoice->refresh();
        $this->assertSame('50000.00', (string) $invoice->paid_amount);
        $this->assertSame('paid', $invoice->status);
        $this->assertNotNull($invoice->paid_at);
        $this->assertSame('50000.00', (string) $second->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function partial_refunds_consume_excess_first_without_double_decrement(): void
    {
        // 80k taken against a 50k invoice: credited 50k, excess 30k.
        [$user, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $payment = $this->makePendingPayment($user, $invoice, 80000);
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => $payment->gateway_reference,
                'amount' => 8000000,
                'currency' => 'NGN',
                'status' => 'success',
            ],
        ])->assertOk();
        $this->assertSame('50000.00', (string) $payment->fresh()->credited_amount);

        $admin = $this->adminHeaders();
        $this->fakePaystackRefund('processed', 880100);

        // Excess refund (auto-created, 30k): invoice untouched.
        $excessRefund = Refund::where('payment_id', $payment->id)->firstOrFail();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$excessRefund->id}/approve")
            ->assertOk()->assertJsonPath('data.credited_amount', '0.00');
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        // Next 20k is all credited money: invoice drops to 30k.
        $secondId = $this->requestRefund($token, $payment->id, 20000);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$secondId}/approve")
            ->assertOk()->assertJsonPath('data.credited_amount', '20000.00');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('partial', $invoice->fresh()->status);

        // Final 30k credited: invoice back to zero, exactly once each.
        $thirdId = $this->requestRefund($token, $payment->id, 30000);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$thirdId}/approve")
            ->assertOk()->assertJsonPath('data.credited_amount', '30000.00');
        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('80000.00', (string) $payment->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function single_refund_spanning_excess_and_credited_decrements_only_credited_part(): void
    {
        [$user, $token, , $invoice, $payment] = $this->makePaidPayment(80000, credited: 50000, invoiceAmount: 50000);
        $admin = $this->adminHeaders();

        // 40k refund = 30k excess + 10k credited.
        $refundId = $this->requestRefund($token, $payment->id, 40000);
        $this->fakePaystackRefund('processed', 880200);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.credited_amount', '10000.00');

        $this->assertSame('40000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('partial', $invoice->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function credited_backfill_allocates_by_paid_at_up_to_invoice_total(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(50000, 50000, 'paid');
        $early = Payment::create([
            'user_id' => $user->id, 'invoice_id' => $invoice->id, 'amount' => 30000,
            'currency' => 'NGN', 'gateway' => 'paystack',
            'gateway_reference' => 'PAY-' . strtoupper(Str::random(10)),
            'status' => 'successful', 'paid_at' => now()->subDays(2),
            'credited_amount' => null, 'overpayment_amount' => 0,
        ]);
        $late = Payment::create([
            'user_id' => $user->id, 'invoice_id' => $invoice->id, 'amount' => 40000,
            'currency' => 'NGN', 'gateway' => 'paystack',
            'gateway_reference' => 'PAY-' . strtoupper(Str::random(10)),
            'status' => 'successful', 'paid_at' => now()->subDay(),
            'credited_amount' => null, 'overpayment_amount' => 0,
        ]);
        $processedRefund = Refund::create([
            'payment_id' => $late->id, 'invoice_id' => $invoice->id,
            'requested_by' => $user->id, 'amount' => 15000, 'currency' => 'NGN',
            'reason' => 'Legacy processed refund.', 'status' => Refund::STATUS_PROCESSED,
            'gateway' => 'paystack', 'processed_at' => now(),
        ]);

        $migration = require database_path('migrations/0001_01_01_000090_money_fix_round_schema.php');
        foreach (['backfillCreditedAmounts', 'backfillRefundCreditedAmounts'] as $method) {
            $ref = new \ReflectionMethod($migration, $method);
            $ref->setAccessible(true);
            $ref->invoke($migration);
        }

        // Earliest money fills the invoice; later money is excess.
        $this->assertSame('30000.00', (string) $early->fresh()->credited_amount);
        $this->assertSame('20000.00', (string) $late->fresh()->credited_amount);
        $this->assertSame('20000.00', (string) $late->fresh()->overpayment_amount);
        $this->assertSame('overpayment', $late->fresh()->reconciliation_flag);
        // 15k processed refund consumed excess (20k) first: credited 0.
        $this->assertSame('0.00', (string) $processedRefund->fresh()->credited_amount);
    }

    // ------------------------------------------------------------------
    // 2. Concurrent refund issuance CAS
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function retry_claim_is_atomic_clears_stale_reference_and_posts_once(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_FAILED,
            'attempts' => 1,
            'gateway_refund_reference' => '111111',
        ]);

        $posts = 0;
        $observedAtPost = null;
        Http::fake([
            'api.paystack.co/refund*' => function ($request) use (&$posts, &$observedAtPost, $refundId) {
                if ($request->method() === 'GET') {
                    // Retry proof-of-absence: complete empty list.
                    return Http::response([
                        'status' => true, 'data' => [], 'meta' => ['pageCount' => 1],
                    ], 200);
                }
                $posts++;
                $row = Refund::find($refundId);
                $observedAtPost = [
                    'status' => $row->status,
                    'claim_token' => $row->claim_token,
                    'gateway_refund_reference' => $row->gateway_refund_reference,
                ];

                return Http::response([
                    'status' => true,
                    'data' => ['id' => 222222, 'amount' => $request['amount'], 'status' => 'pending'],
                ], 200);
            },
        ]);

        $admin = $this->adminHeaders();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.gateway_refund_reference', '222222');

        // At POST time the winner held the CAS claim and the stale
        // reference had been cleared.
        $this->assertSame(Refund::STATUS_PROCESSING, $observedAtPost['status']);
        $this->assertNotEmpty($observedAtPost['claim_token']);
        $this->assertNull($observedAtPost['gateway_refund_reference']);
        // Claim released once the gateway accepted.
        $this->assertNull(Refund::find($refundId)->claim_token);

        // Loser paths: retry/approve again -> 409, no second POST.
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")->assertStatus(409);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")->assertStatus(409);
        $this->assertSame(1, $posts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function fresh_claim_blocks_retry_and_stale_claim_needs_proof_of_absence(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        // Winner in flight: fresh claim in processing.
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING,
            'attempts' => 1,
            'claim_token' => (string) Str::uuid(),
            'claim_claimed_at' => now(),
        ]);
        $gatewayCalls = 0;
        $postCount = 0;
        Http::fake(function ($request) use (&$gatewayCalls, &$postCount) {
            $gatewayCalls++;
            if ($request->method() === 'POST') {
                $postCount++;

                return Http::response([
                    'status' => true,
                    'data' => ['id' => 333333, 'amount' => $request['amount'], 'status' => 'pending'],
                ], 200);
            }

            return Http::response(['status' => true, 'data' => [], 'meta' => ['pageCount' => 1]], 200);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")->assertStatus(409);
        $this->assertSame(0, $gatewayCalls, 'Fresh claim must not trigger any gateway call.');

        // Claim goes stale: re-issue only after proof-of-absence
        // (empty refund list), then exactly one POST.
        Refund::whereKey($refundId)->update(['claim_claimed_at' => now()->subMinutes(30)]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.gateway_refund_reference', '333333');
        $this->assertSame(1, $postCount);
    }

    // ------------------------------------------------------------------
    // 3. Parked mismatch
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function late_failed_webhook_does_not_unpark_mismatch_or_release_cap(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $admin = $this->adminHeaders();

        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 880300, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/approve")->assertStatus(502);
        $this->assertTrue(Refund::find($refundId)->isParkedMismatch());

        // Late refund.failed for the same gateway refund.
        $this->postPaystackWebhook([
            'event' => 'refund.failed',
            'data' => [
                'id' => 880300,
                'amount' => 1500000,
                'status' => 'failed',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();

        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_PROCESSING, $refund->status);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        // Cap still reserved.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 35000,
                'reason' => 'Over-claim while parked.',
            ])->assertStatus(422);

        // Admin acceptance still settles at the gateway amount.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertOk()->assertJsonPath('data.status', 'processed');
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function accept_gateway_amount_is_bounded_and_needs_confirmation(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $admin = $this->adminHeaders();

        // Gateway amount above the payment amount: cannot accept.
        $tooBigId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($tooBigId)->update([
            'status' => Refund::STATUS_PROCESSING,
            'gateway_amount' => 60000,
            'gateway_refund_reference' => '880400',
            'gateway_response' => ['id' => 880400, 'amount' => 6000000, 'status' => 'processed'],
            'attempts' => 1,
        ]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$tooBigId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($tooBigId)->status);

        // No stored gateway confirmation: cannot accept an invented amount.
        Refund::whereKey($tooBigId)->update([
            'gateway_amount' => 15000,
            'gateway_refund_reference' => null,
            'gateway_response' => null,
        ]);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$tooBigId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($tooBigId)->status);
    }

    // ------------------------------------------------------------------
    // 4. Proof-of-absence
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function unclaimed_gateway_refund_any_amount_blocks_reissue(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);
        $admin = $this->adminHeaders();

        // A mismatched-amount gateway refund exists, unclaimed. The old
        // code ignored it and re-issued (double refund).
        $posts = 0;
        $listItem = ['id' => 999001, 'amount' => 1234500, 'status' => 'processed'];
        Http::fake(function ($request) use (&$posts, &$listItem) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response([
                    'status' => true,
                    'data' => ['id' => 999002, 'amount' => $request['amount'], 'status' => 'pending'],
                ], 200);
            }

            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return Http::response([
                'status' => true,
                'data' => (($query['page'] ?? '1') === '1') ? [$listItem] : [],
                'meta' => ['pageCount' => 1],
            ], 200);
        });
        $this->withHeaders($admin)->postJson("/api/v1/admin/refunds/{$refundId}/retry")->assertStatus(409);
        $this->assertSame(0, $posts);
        $this->assertSame(Refund::STATUS_APPROVED, Refund::find($refundId)->status);

        // Once that gateway refund is claimed by a sibling local refund
        // (merchant_note), absence for THIS refund is proven and retry
        // issues exactly one POST.
        $sibling = Refund::create([
            'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
            'requested_by' => $payment->user_id, 'amount' => 12345, 'currency' => 'NGN',
            'reason' => 'Sibling refund.', 'status' => Refund::STATUS_PROCESSING,
            'gateway' => 'paystack',
        ]);
        $listItem['merchant_note'] = 'Refund #' . $sibling->id . ': sibling';
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $this->assertSame(1, $posts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function merchant_note_match_adopts_mismatched_gateway_refund_as_parked(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);

        Http::fake(function ($request) use ($refundId) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1') ? [[
                'id' => 999100, 'amount' => 1500000, 'status' => 'processed',
                'merchant_note' => 'Refund #' . $refundId . ': parent request',
            ]] : [];

            return Http::response([
                'status' => true, 'data' => $data, 'meta' => ['pageCount' => 1],
            ], 200);
        });

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertStatus(502);

        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_PROCESSING, $refund->status);
        $this->assertTrue($refund->isParkedMismatch());
        $this->assertSame('15000.00', (string) $refund->gateway_amount);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function truncated_refund_list_is_not_proof_of_absence(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_APPROVED, 'attempts' => 1, 'approved_at' => now(),
        ]);

        $gets = 0;
        $posts = 0;
        Http::fake(function ($request) use (&$gets, &$posts) {
            if ($request->method() === 'POST') {
                $posts++;
            } else {
                $gets++;
            }

            return Http::response([
                'status' => true, 'data' => [], 'meta' => ['pageCount' => 101],
            ], 200);
        });

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);
        $this->assertSame(1, $gets, 'Truncation must be detected from pageCount, not by walking past the cap.');
        $this->assertSame(0, $posts);
    }

    // ------------------------------------------------------------------
    // 5. Reconciliation resolution
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconciliation_credit_settles_failed_payment_and_is_idempotent(): void
    {
        [$user, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $payment = $this->makePendingPayment($user, $invoice, 50000);
        $payment->update(['status' => 'failed']);

        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => $payment->gateway_reference,
                'amount' => 5000000, 'currency' => 'NGN', 'status' => 'success',
                'customer' => ['email' => $user->email],
            ],
        ])->assertOk();

        $record = PaymentReconciliation::firstOrFail();
        $this->assertSame('flagged', $record->status);
        $this->assertSame($user->email, $record->payer_email);

        // Parents cannot resolve; finance can.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertForbidden();

        $admin = $this->adminHeaders();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Verified in Paystack dashboard.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'resolved_credit')
            ->assertJsonPath('data.payment.status', 'successful')
            ->assertJsonPath('data.payment.credited_amount', '50000.00');

        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.reconciliation_resolved']);

        // Second resolution: 409, no double credit.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertStatus(409);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconciliation_refund_for_unknown_reference_captures_payer_and_returns_money(): void
    {
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'id' => 424242,
                'reference' => 'PAY-UNKNOWNREF9999',
                'amount' => 1234500, 'currency' => 'NGN', 'status' => 'success',
                'channel' => 'card',
                'customer' => ['email' => 'payer@example.com', 'first_name' => 'Payer', 'last_name' => 'One'],
            ],
        ])->assertOk();

        $record = PaymentReconciliation::firstOrFail();
        $this->assertSame('payer@example.com', $record->payer_email);
        $this->assertSame('424242', $record->payload['transaction_id']);
        $this->assertSame('12345.00', $record->payload['amount']);

        $admin = $this->adminHeaders();
        $response = $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'refund', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'reason' => 'Unknown payer, return the money.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'resolved_refund')
            ->assertJsonPath('data.refund.amount', '12345.00')
            ->assertJsonPath('data.refund.status', 'requested')
            ->assertJsonPath('data.payment.credited_amount', '0.00')
            ->assertJsonPath('data.payment.overpayment_amount', '12345.00');

        // Approving the refund returns the money; no invoice is touched.
        // Maker-checker: the resolving admin requested it, so a
        // different admin approves.
        $refundId = $response->json('data.refund.id');
        $this->fakePaystackRefund('processed', 880500);
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertForbidden();
        $checker = \App\Models\User::factory()->create(['role' => 'finance_officer']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($checker))
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.credited_amount', '0.00');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'refund', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertStatus(409);
        $this->assertSame(1, Refund::where('idempotency_key', 'reconciliation:' . $record->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconciliation_credit_unknown_reference_needs_invoice_and_flags_excess(): void
    {
        [, , , $invoice] = $this->makeParentWithInvoice(50000);
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PAY-UNKNOWNREF8888',
                'amount' => 6000000, 'currency' => 'NGN', 'status' => 'success',
                'customer' => ['email' => 'someone@example.com'],
            ],
        ])->assertOk();
        $record = PaymentReconciliation::firstOrFail();
        $admin = $this->adminHeaders();

        // No invoice target: cannot credit.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'),
            ])->assertStatus(422);
        $this->assertSame('flagged', $record->fresh()->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit', 'expected_amount' => \App\Models\PaymentReconciliation::whereKey($record->id)->value('amount'), 'invoice_id' => $invoice->id,
            ])->assertOk()
            ->assertJsonPath('data.status', 'resolved_credit')
            ->assertJsonPath('data.payment.credited_amount', '50000.00')
            ->assertJsonPath('data.payment.overpayment_amount', '10000.00')
            ->assertJsonPath('data.refund.amount', '10000.00')
            ->assertJsonPath('data.refund.status', 'requested');

        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconciliation_dismiss_requires_reason(): void
    {
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PAY-UNKNOWNREF7777',
                'amount' => 100000, 'currency' => 'NGN', 'status' => 'success',
            ],
        ])->assertOk();
        $record = PaymentReconciliation::firstOrFail();
        $admin = $this->adminHeaders();

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertStatus(422);
        $this->assertSame('flagged', $record->fresh()->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Duplicate of a refunded charge; verified.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertOk()->assertJsonPath('data.status', 'resolved_dismissed');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'dismiss', 'reason' => 'Again.',
                'expected_amount' => (float) $record->fresh()->amount,
            ])->assertStatus(409);
    }

    // ------------------------------------------------------------------
    // 5b. Idempotency amount immutability + previous-reference verify
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function amount_changing_idempotency_retry_is_rejected_and_previous_reference_verifies(): void
    {
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = ['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'money-fix-1'];

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::sequence()
                ->push(['status' => false, 'message' => 'boom'], 500)
                ->push([
                    'status' => true,
                    'data' => ['authorization_url' => 'https://checkout.paystack.com/x', 'access_code' => 'x'],
                ], 200),
        ]);

        $failed = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertStatus(502);
        $oldReference = $failed->json('data.payment.reference');

        // Amount-mutating retry: rejected, row untouched (orphan probe).
        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', [
                'invoice_id' => $invoice->id, 'amount' => 20000,
            ])->assertStatus(422);
        $payment = Payment::firstOrFail();
        $this->assertSame('50000.00', (string) $payment->amount);
        $this->assertSame('failed', $payment->status);
        $this->assertSame($oldReference, $payment->gateway_reference);

        // Same-amount retry supersedes the reference.
        $retried = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $this->assertNotSame($oldReference, $retried->json('data.reference'));

        // Verify with the OLD reference queries the gateway for that
        // reference and credits exactly once.
        Http::fake(function ($request) use ($oldReference) {
            $this->assertStringContainsString('/transaction/verify/' . $oldReference, $request->url());

            return Http::response([
                'status' => true,
                'data' => [
                    'reference' => $oldReference, 'amount' => 5000000,
                    'currency' => 'NGN', 'status' => 'success',
                ],
            ], 200);
        });
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $oldReference])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'successful')
            ->assertJsonPath('data.payment.credited_amount', '50000.00');
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_idempotency_amount_change_is_rejected(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $headers = ['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'refund-money-1'];

        $this->withHeaders($headers)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 10000, 'reason' => 'Partial refund please.',
            ])->assertCreated();

        $this->withHeaders($headers)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id, 'amount' => 20000, 'reason' => 'Partial refund please.',
            ])->assertStatus(422);
        $this->assertDatabaseCount('refunds', 1);
    }

    // ------------------------------------------------------------------
    // 6. Reservation clock / replay-after-partial
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function replay_refreshes_reservation_clock(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = ['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'reserve-1'];

        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();

        // Reservation would have expired 25h after creation...
        Payment::query()->update([
            'created_at' => now()->subHours(25),
            'reservation_refreshed_at' => now()->subHours(25),
        ]);

        // ...but replaying the live checkout refreshes the clock.
        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $this->assertTrue(
            Payment::firstOrFail()->reservation_refreshed_at->gt(now()->subMinute()),
        );

        // So a second checkout for the same balance is still blocked.
        $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'reserve-2'])
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertStatus(422);
        $this->assertDatabaseCount('payments', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function replay_after_partial_payment_caps_checkout_to_balance(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = ['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'partial-1'];

        $created = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $oldReference = $created->json('data.reference');
        $this->assertSame('50000.00', $created->json('data.payment.amount'));

        // A 20k partial payment lands another way.
        $invoice->update(['paid_amount' => 20000, 'status' => 'partial']);

        // Replay must not hand back the 50k checkout: it is capped to
        // the 30k balance on the same row with a fresh reference.
        $replayed = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $this->assertSame('30000.00', $replayed->json('data.payment.amount'));
        $this->assertNotSame($oldReference, $replayed->json('data.reference'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertContains($oldReference, Payment::firstOrFail()->previous_gateway_references);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array{0: User, 1: string, 2: Student, 3: Invoice} */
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

    /** @return array{0: User, 1: string, 2: Student, 3: Invoice, 4: Payment, 5: Receipt} */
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

    private function fakePaystackInitialize(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test123',
                    'access_code' => 'test123',
                ],
            ], 200),
        ]);
    }

    private function fakePaystackRefund(string $status, int $refundId): void
    {
        $nextId = $refundId;
        Http::fake([
            'api.paystack.co/refund*' => function ($request) use ($status, &$nextId) {
                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => $nextId++,
                        'amount' => $request['amount'],
                        'status' => $status,
                        'transaction' => ['reference' => $request['transaction']],
                    ],
                ], 200);
            },
        ]);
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

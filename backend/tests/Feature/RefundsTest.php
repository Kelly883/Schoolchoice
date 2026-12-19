<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Refunds: pending-inclusive caps, IDOR/role gates, approve/reject/
 * retry state machine, exactly-once accounting on processed, webhook
 * idempotency, refresh polling. All gateway traffic is Http::fake'd;
 * TestCase prevents stray requests. No real refunds ever.
 */
class RefundsTest extends TestCase
{
    // ------------------------------------------------------------------
    // Parent requests + caps
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_requests_full_refund_by_default_and_reserves_the_balance(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'reason' => 'Child withdrew before term started.',
            ])->assertCreated();

        $response->assertJsonPath('data.amount', '50000.00');
        $response->assertJsonPath('data.status', 'requested');
        $response->assertJsonPath('data.gateway', 'paystack');

        // The pending request reserves the whole payment: nothing left
        // to refund, and the payments list says so truthfully.
        $payments = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/parent/payments')->assertOk();
        $payments->assertJsonPath('data.0.refundable_amount', '0.00');
        $payments->assertJsonPath('data.0.reserved_refund_amount', '50000.00');
        $payments->assertJsonPath('data.0.refunded_amount', '0.00');
        $payments->assertJsonPath('data.0.refund_state', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_cap_includes_pending_requests(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $headers = ['Authorization' => 'Bearer ' . $token];
        $request = fn ($amount) => $this->withHeaders($headers)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'reason' => 'Partial refund please.',
            ]);

        $request(30000)->assertCreated();
        // 30000 already reserved by the pending request: 20000.01 over-claims.
        $request(20000.01)->assertStatus(422);
        $request(20000)->assertCreated();
        // Fully reserved now.
        $request(1)->assertStatus(422);

        $this->assertDatabaseCount('refunds', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_cannot_request_or_view_another_parents_refund(): void
    {
        [, $tokenA, , , $paymentA] = $this->makePaidPayment(50000);
        [, $tokenB] = $this->makePaidPayment(30000);

        $refundId = $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $paymentA->id,
                'amount' => 10000,
                'reason' => 'Duplicate payment.',
            ])->assertCreated()->json('data.id');

        // IDOR: another parent's payment and refund are 404, not 403.
        $this->withHeader('Authorization', 'Bearer ' . $tokenB)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $paymentA->id,
                'amount' => 1000,
                'reason' => 'Not my payment.',
            ])->assertStatus(404);

        $this->withHeader('Authorization', 'Bearer ' . $tokenB)
            ->getJson("/api/v1/parent/refunds/{$refundId}")->assertStatus(404);

        $listB = $this->withHeader('Authorization', 'Bearer ' . $tokenB)
            ->getJson('/api/v1/parent/refunds')->assertOk();
        $this->assertCount(0, $listB->json('data'));

        $listA = $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->getJson('/api/v1/parent/refunds')->assertOk();
        $this->assertCount(1, $listA->json('data'));
        $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->getJson("/api/v1/parent/refunds/{$refundId}")
            ->assertOk()->assertJsonPath('data.id', $refundId);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_role_gates(): void
    {
        [, $parentToken, , , $payment] = $this->makePaidPayment(50000);

        foreach (['student', 'teacher'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $headers = ['Authorization' => 'Bearer ' . $this->createToken($user)];
            $this->withHeaders($headers)->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'reason' => 'Please refund.',
            ])->assertStatus(403);
            $this->withHeaders($headers)->getJson('/api/v1/admin/refunds')->assertStatus(403);
        }

        // Parents cannot use the admin queue or decisions.
        $headers = ['Authorization' => 'Bearer ' . $parentToken];
        $this->withHeaders($headers)->getJson('/api/v1/admin/refunds')->assertStatus(403);
        $this->withHeaders($headers)->postJson('/api/v1/admin/refunds/1/approve')->assertStatus(403);

        // Finance officer can.
        $finance = User::factory()->create(['role' => 'finance_officer']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($finance))
            ->getJson('/api/v1/admin/refunds')->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_request_validation_and_state_checks(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $headers = ['Authorization' => 'Bearer ' . $token];

        // Reason required.
        $this->withHeaders($headers)->postJson('/api/v1/parent/refunds', [
            'payment_id' => $payment->id,
        ])->assertStatus(422);

        // Over the payment amount.
        $this->withHeaders($headers)->postJson('/api/v1/parent/refunds', [
            'payment_id' => $payment->id,
            'amount' => 50000.01,
            'reason' => 'Too much.',
        ])->assertStatus(422);

        // Non-successful payments are not refundable.
        $pending = Payment::create([
            'user_id' => $payment->user_id,
            'invoice_id' => $invoice->id,
            'amount' => 1000,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'gateway_reference' => 'PAY-PENDING1',
            'status' => 'pending',
        ]);
        $this->withHeaders($headers)->postJson('/api/v1/parent/refunds', [
            'payment_id' => $pending->id,
            'reason' => 'Never paid.',
        ])->assertStatus(422);

        $this->assertDatabaseCount('refunds', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_request_idempotency_key_replays_without_double_reserving(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => 'refund-attempt-1',
        ];
        $payload = [
            'payment_id' => $payment->id,
            'amount' => 20000,
            'reason' => 'Overpaid by mistake.',
        ];

        $first = $this->withHeaders($headers)->postJson('/api/v1/parent/refunds', $payload)->assertCreated();
        $second = $this->withHeaders($headers)->postJson('/api/v1/parent/refunds', $payload)->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('refunds', 1);
    }

    // ------------------------------------------------------------------
    // Reject
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function reject_requires_reason_releases_reservation_and_is_terminal(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->requestRefund($token, $payment->id, 50000);

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/reject", [])
            ->assertStatus(422);

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/reject", [
                'reason' => 'Fees are non-refundable after resumption.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Fees are non-refundable after resumption.');

        // Reservation released: the parent can request again in full.
        $this->requestRefund($token, $payment->id, 50000);

        // Rejected is terminal for both approve and reject.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")->assertStatus(409);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/reject", ['reason' => 'Again.'])
            ->assertStatus(409);
    }

    // ------------------------------------------------------------------
    // Approve: accounting
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function approve_partial_refund_processed_synchronously_applies_accounting_once(): void
    {
        $this->fakePaystackRefund('processed', refundId: 555);
        [, $token, , $invoice, $payment, $receipt] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->requestRefund($token, $payment->id, 20000);

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.gateway_refund_reference', '555')
            ->assertJsonPath('data.payment.refunded_amount', '20000.00')
            ->assertJsonPath('data.payment.refund_state', 'partially_refunded')
            // Payment status stays successful; refund state is separate.
            ->assertJsonPath('data.payment.status', 'successful');

        // Integer kobo + original transaction reference to Paystack.
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/refund')
            && $request['transaction'] === $payment->gateway_reference
            && $request['amount'] === 2000000);

        $invoice->refresh();
        $this->assertSame('30000.00', (string) $invoice->paid_amount);
        $this->assertSame('partial', $invoice->status);
        $this->assertNull($invoice->paid_at);

        // Partial refund: receipt stays valid with a refund note.
        $this->assertNull($receipt->fresh()->voided_at);
        $receipts = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/parent/receipts')->assertOk();
        $this->assertStringContainsString('Partially refunded', (string) $receipts->json('data.0.refund_note'));
        $this->assertNull($receipts->json('data.0.voided_at'));

        // Audit trail for every transition.
        foreach (['refund.requested', 'refund.approved', 'refund.gateway_processed'] as $action) {
            $this->assertTrue(
                AuditLog::where('action', $action)->where('model_id', $refundId)->exists(),
                "missing audit {$action}",
            );
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function approve_full_refund_voids_receipt_and_reopens_invoice(): void
    {
        $this->fakePaystackRefund('processed', refundId: 556);
        [, $token, , $invoice, $payment, $receipt] = $this->makePaidPayment(50000);

        $refundId = $this->requestRefund($token, $payment->id, null);
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.payment.refund_state', 'refunded');

        $invoice->refresh();
        $this->assertSame('0.00', (string) $invoice->paid_amount);
        $this->assertSame('pending', $invoice->status);
        $this->assertNull($invoice->paid_at);

        $receipt->refresh();
        $this->assertNotNull($receipt->voided_at);
        $this->assertStringContainsString('fully refunded', (string) $receipt->void_reason);

        // Nothing left to refund.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 1,
                'reason' => 'One more.',
            ])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function processing_refund_does_not_move_accounting_until_webhook_confirms(): void
    {
        $this->fakePaystackRefund('pending', refundId: 557);
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');

        // Processing is not refunded money.
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('0.00', (string) $payment->fresh()->refunded_amount);

        // Second approve on a processing refund conflicts.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")->assertStatus(409);

        $payload = [
            'event' => 'refund.processed',
            'data' => [
                'id' => 557,
                'amount' => 2000000,
                'status' => 'processed',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ];
        $this->postPaystackWebhook($payload)->assertOk();
        $this->assertSame('processed', Refund::find($refundId)->status);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        // Duplicate webhook: idempotent, no double decrement.
        $this->postPaystackWebhook($payload)->assertOk();
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);

        // Processed is terminal for approve/retry.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")->assertStatus(409);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")->assertStatus(409);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_refund_failed_releases_cap_and_retry_succeeds_without_double_decrement(): void
    {
        $posts = 0;
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'GET') {
                // Retry proof-of-absence list: only the failed entry.
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
                $data = (($query['page'] ?? '1') === '1')
                    ? [['id' => 558, 'amount' => 5000000, 'status' => 'failed']]
                    : [];

                return Http::response([
                    'status' => true, 'data' => $data, 'meta' => ['pageCount' => 1],
                ], 200);
            }
            $posts++;

            return Http::response([
                'status' => true,
                'data' => $posts === 1
                    ? ['id' => 558, 'amount' => 5000000, 'status' => 'pending']
                    : ['id' => 559, 'amount' => 5000000, 'status' => 'processed'],
            ], 200);
        });
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->requestRefund($token, $payment->id, 50000);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');

        $this->postPaystackWebhook([
            'event' => 'refund.failed',
            'data' => [
                'id' => 558,
                'amount' => 5000000,
                'status' => 'failed',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();

        $refund = Refund::find($refundId);
        $this->assertSame('failed', $refund->status);
        $this->assertNotEmpty($refund->failure_reason);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        // Retry on the same row; gateway now confirms synchronously.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processed');

        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('50000.00', (string) $payment->fresh()->refunded_amount);
        $this->assertSame(2, Refund::find($refundId)->attempts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function gateway_refusal_marks_failed_with_reason_then_retry_recovers(): void
    {
        Http::fake([
            'api.paystack.co/refund' => Http::sequence()
                ->push(['status' => false, 'message' => 'Refund amount exceeds transaction amount'], 400)
                ->push([
                    'status' => true,
                    'data' => ['id' => 560, 'amount' => 1000000, 'status' => 'processed'],
                ], 200),
        ]);
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->requestRefund($token, $payment->id, 10000);

        $failed = $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);
        $failed->assertJsonPath('data.status', 'failed');
        $this->assertStringContainsString('exceeds transaction amount', (string) $failed->json('data.failure_reason'));
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $this->assertSame('40000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('10000.00', (string) $payment->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_amount_mismatch_parks_refund_without_accounting(): void
    {
        $this->fakePaystackRefund('pending', refundId: 561);
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);

        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');

        // Gateway claims a different amount was refunded.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 561,
                'amount' => 1500000,
                'status' => 'processed',
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();

        $refund = Refund::find($refundId);
        $this->assertSame('processing', $refund->status);
        $this->assertStringContainsString('does not match', (string) $refund->failure_reason);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('0.00', (string) $payment->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unknown_refund_webhooks_ack_without_touching_state(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 10000);

        // Unknown gateway refund id + unknown transaction.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => ['id' => 999999, 'amount' => 1000000, 'transaction' => ['reference' => 'PAY-NOPE']],
        ])->assertOk();

        // A merely requested refund cannot be settled by a webhook.
        $this->postPaystackWebhook([
            'event' => 'refund.processed',
            'data' => [
                'id' => 562,
                'amount' => 1000000,
                'transaction' => ['reference' => $payment->gateway_reference],
            ],
        ])->assertOk();

        $this->assertSame('requested', Refund::find($refundId)->status);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
    }

    // ------------------------------------------------------------------
    // Refresh
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function refresh_polls_gateway_and_settles_exactly_once(): void
    {
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'POST' && str_ends_with($path, '/refund')) {
                return Http::response([
                    'status' => true,
                    'data' => ['id' => 563, 'amount' => 2000000, 'status' => 'pending'],
                ], 200);
            }
            if ($request->method() === 'GET' && str_ends_with($path, '/refund/563')) {
                return Http::response([
                    'status' => true,
                    'data' => ['id' => 563, 'amount' => 2000000, 'status' => 'processed'],
                ], 200);
            }

            return Http::response(['status' => false], 404);
        });

        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->requestRefund($token, $payment->id, 20000);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);

        // Refresh on a processed refund is a no-op (no gateway call).
        Http::assertSentCount(2);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        Http::assertSentCount(2);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refresh_adopts_gateway_refund_after_crash_mid_approve(): void
    {
        // Simulate a crash after Paystack accepted but before we stored
        // the refund id: status approved, no gateway_refund_reference.
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => 'approved',
            'approved_at' => now(),
            'attempts' => 1,
        ]);

        Http::fake(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $data = (($query['page'] ?? '1') === '1')
                ? [['id' => 564, 'amount' => 2000000, 'status' => 'processed']]
                : [];

            return Http::response([
                'status' => true, 'data' => $data, 'meta' => ['pageCount' => 1],
            ], 200);
        });

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/refresh")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.gateway_refund_reference', '564');
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
    }

    // ------------------------------------------------------------------
    // Flutterwave
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function flutterwave_refund_uses_stored_transaction_id_and_naira_amount(): void
    {
        Http::fake([
            'api.flutterwave.com/v3/transactions/98765/refund' => Http::response([
                'status' => 'success',
                'data' => ['id' => 777, 'tx_id' => 98765, 'amount_refunded' => 15000, 'status' => 'completed'],
            ], 200),
        ]);
        [, $token, , $invoice, $payment] = $this->makePaidPayment(
            50000,
            gateway: 'flutterwave',
            gatewayResponse: ['id' => 98765, 'tx_ref' => 'FLW-TEST', 'status' => 'successful'],
        );

        $refundId = $this->requestRefund($token, $payment->id, 15000);
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.gateway_refund_reference', '777');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/transactions/98765/refund')
            && $request['amount'] == 15000);
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function flutterwave_refund_without_stored_transaction_id_fails_honestly(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000, gateway: 'flutterwave');

        $refundId = $this->requestRefund($token, $payment->id, 15000);
        $response = $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);

        $response->assertJsonPath('data.status', 'failed');
        $this->assertStringContainsString('dashboard', (string) $response->json('data.failure_reason'));
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function flutterwave_refund_webhook_settles_and_unknown_shapes_ack(): void
    {
        Http::fake([
            'api.flutterwave.com/v3/transactions/98765/refund' => Http::response([
                'status' => 'success',
                'data' => ['id' => 778, 'tx_id' => 98765, 'amount_refunded' => 15000, 'status' => 'pending'],
            ], 200),
        ]);
        [, $token, , $invoice, $payment] = $this->makePaidPayment(
            50000,
            gateway: 'flutterwave',
            gatewayResponse: ['id' => 98765, 'status' => 'successful'],
        );

        $refundId = $this->requestRefund($token, $payment->id, 15000);
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        $headers = ['verif-hash' => (string) config('services.flutterwave.webhook_secret_hash')];

        // Unknown shape: acked, nothing moves.
        $this->withHeaders($headers)->postJson('/api/v1/payments/flutterwave/webhook', [
            'event' => 'refund.completed',
            'data' => ['something' => 'else'],
        ])->assertOk();
        $this->assertSame('processing', Refund::find($refundId)->status);

        // Matched by refund id + completed status: settles once.
        $payload = [
            'event' => 'refund.completed',
            'data' => ['id' => 778, 'amount_refunded' => 15000, 'status' => 'completed'],
        ];
        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/flutterwave/webhook', $payload)->assertOk();
        $this->assertSame('processed', Refund::find($refundId)->status);
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);

        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/flutterwave/webhook', $payload)->assertOk();
        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
    }

    // ------------------------------------------------------------------
    // Admin-initiated + queue
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_initiated_refund_uses_same_caps_and_is_visible_to_parent(): void
    {
        $this->fakePaystackRefund('processed', refundId: 565);
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $admin = User::factory()->create(['role' => 'school_admin']);
        $adminHeaders = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Over cap and missing payment are refused.
        $this->withHeaders($adminHeaders)->postJson('/api/v1/admin/refunds', [
            'payment_id' => $payment->id,
            'amount' => 60000,
            'reason' => 'Too much.',
        ])->assertStatus(422);
        $this->withHeaders($adminHeaders)->postJson('/api/v1/admin/refunds', [
            'payment_id' => 999999,
            'amount' => 1000,
            'reason' => 'Ghost payment.',
        ])->assertStatus(404);

        $created = $this->withHeaders($adminHeaders)->postJson('/api/v1/admin/refunds', [
            'payment_id' => $payment->id,
            'amount' => 5000,
            'reason' => 'Bursary adjustment agreed with parent.',
        ])->assertCreated();
        $created->assertJsonPath('data.status', 'requested');
        $created->assertJsonPath('data.requested_by', $admin->id);
        $refundId = $created->json('data.id');

        // Parent sees the admin-initiated refund on their payment.
        $list = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/parent/refunds')->assertOk();
        $this->assertCount(1, $list->json('data'));

        // Approval is a separate explicit step by a DIFFERENT admin
        // (maker-checker: the requesting admin cannot approve).
        $checker = User::factory()->create(['role' => 'school_admin']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($checker))
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $this->assertSame('45000.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_queue_filters_by_status_and_gateway(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        [, $token2, , , $payment2] = $this->makePaidPayment(30000, gateway: 'flutterwave');
        $adminHeaders = $this->adminHeaders();

        $first = $this->requestRefund($token, $payment->id, 10000);
        $this->requestRefund($token2, $payment2->id, 10000);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$first}/reject", ['reason' => 'Not eligible.'])
            ->assertOk();

        $requested = $this->withHeaders($adminHeaders)
            ->getJson('/api/v1/admin/refunds?status=requested')->assertOk();
        $this->assertSame(1, $requested->json('data.total'));
        $this->assertSame('flutterwave', $requested->json('data.data.0.gateway'));
        $this->assertNotNull($requested->json('data.data.0.payment.gateway_reference'));
        $this->assertNotNull($requested->json('data.data.0.requested_by_user.email'));

        $rejected = $this->withHeaders($adminHeaders)
            ->getJson('/api/v1/admin/refunds?status=rejected&gateway=paystack')->assertOk();
        $this->assertSame(1, $rejected->json('data.total'));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Parent + child + fully-paid invoice + successful payment + receipt.
     *
     * @return array{0: User, 1: string, 2: Student, 3: Invoice, 4: Payment, 5: Receipt}
     */
    private function makePaidPayment(
        float $amount,
        string $gateway = 'paystack',
        ?array $gatewayResponse = null,
    ): array {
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
        $reference = ($gateway === 'paystack' ? 'PAY-' : 'FLW-') . strtoupper(Str::random(10));
        $payment = Payment::create([
            'user_id' => $user->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'currency' => 'NGN',
            'gateway' => $gateway,
            'gateway_reference' => $reference,
            'gateway_response' => $gatewayResponse,
            'status' => 'successful',
            'paid_at' => now(),
            'verified_at' => now(),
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

    private function fakePaystackRefund(string $status, int $refundId): void
    {
        Http::fake([
            'api.paystack.co/refund*' => function ($request) use ($status, $refundId) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'status' => true, 'data' => [], 'meta' => ['pageCount' => 1],
                    ], 200);
                }

                return Http::response([
                    'status' => true,
                    'message' => 'Refund has been queued for processing',
                    'data' => [
                        'id' => $refundId,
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

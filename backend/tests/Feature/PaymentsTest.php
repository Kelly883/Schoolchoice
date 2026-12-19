<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Payments hardening: server-derived amounts, ownership, idempotency,
 * shared verify/webhook reconciliation, webhook signature schemes.
 * All gateway traffic is Http::fake'd; TestCase prevents stray requests.
 */
class PaymentsTest extends TestCase
{
    // ------------------------------------------------------------------
    // Initialize
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function initialize_derives_full_balance_and_creates_pending_payment(): void
    {
        $this->fakePaystackInitialize();
        [$user, $token, $student, $invoice] = $this->makeParentWithInvoice(50000);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/initialize', [
                'invoice_id' => $invoice->id,
            ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.authorization_url', 'https://checkout.paystack.com/test123');
        $response->assertJsonPath('data.payment.amount', '50000.00');
        $response->assertJsonPath('data.payment.status', 'pending');
        $this->assertStringStartsWith('PAY-', $response->json('data.reference'));

        $this->assertDatabaseHas('payments', [
            'user_id' => $user->id,
            'invoice_id' => $invoice->id,
            'gateway' => 'paystack',
            'status' => 'pending',
            'gateway_reference' => $response->json('data.reference'),
        ]);

        // Integer kobo, payer email defaulted, secret key as bearer.
        Http::assertSent(function ($request) use ($user) {
            return str_contains($request->url(), '/transaction/initialize')
                && $request['email'] === $user->email
                && $request['amount'] === 5000000
                && $request['currency'] === 'NGN'
                && $request->hasHeader('Authorization', 'Bearer ' . config('services.paystack.secret_key'));
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function initialize_partial_amount_flutterwave_link_is_normalized(): void
    {
        $this->fakeFlutterwaveInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000, paidAmount: 10000);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/flutterwave/initialize', [
                'invoice_id' => $invoice->id,
                'amount' => 15000,
            ]);

        $response->assertOk();
        $response->assertJsonPath('data.authorization_url', 'https://checkout.flutterwave.com/test123');
        $response->assertJsonPath('data.payment.amount', '15000.00');
        $this->assertStringStartsWith('FLW-', $response->json('data.reference'));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v3/payments')
            && $request['amount'] == 15000
            && $request['currency'] === 'NGN'
            && str_starts_with($request['tx_ref'], 'FLW-'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function initialize_overpayment_is_rejected_without_a_payment_row(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000, paidAmount: 40000);

        // Balance is 10000; asking for more must not reach the gateway.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/initialize', [
                'invoice_id' => $invoice->id,
                'amount' => 10000.01,
            ])->assertStatus(422);

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function initialize_other_parents_invoice_is_forbidden(): void
    {
        $this->fakePaystackInitialize();
        [, , , $invoice] = $this->makeParentWithInvoice(50000);
        [, $otherToken] = $this->makeParentWithInvoice(30000);

        $this->withHeader('Authorization', 'Bearer ' . $otherToken)
            ->postJson('/api/v1/payments/paystack/initialize', [
                'invoice_id' => $invoice->id,
            ])->assertStatus(403);

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function initialize_student_and_teacher_roles_are_denied(): void
    {
        $this->fakePaystackInitialize();
        [, , , $invoice] = $this->makeParentWithInvoice(50000);

        foreach (['student', 'teacher'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->withHeader('Authorization', 'Bearer ' . $this->createToken($user))
                ->postJson('/api/v1/payments/paystack/initialize', [
                    'invoice_id' => $invoice->id,
                ])->assertStatus(403);
        }

        $this->assertDatabaseCount('payments', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function initialize_fully_paid_invoice_is_rejected(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000, paidAmount: 50000, status: 'paid');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/initialize', [
                'invoice_id' => $invoice->id,
            ])->assertStatus(422);

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function idempotency_key_retry_returns_same_payment_with_one_gateway_call(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);

        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => 'checkout-attempt-1',
        ];

        $first = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $second = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertSame($first->json('data.payment.id'), $second->json('data.payment.id'));
        $this->assertSame(
            $first->json('data.authorization_url'),
            $second->json('data.authorization_url'),
        );
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function keyless_double_submit_reuses_pending_checkout(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = ['Authorization' => 'Bearer ' . $token];

        $first = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $second = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function idempotent_replay_after_invoice_settled_elsewhere_is_rejected(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => 'checkout-attempt-2',
        ];

        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();

        // Invoice gets settled through another channel meanwhile.
        $invoice->update(['paid_amount' => 50000, 'status' => 'paid', 'paid_at' => now()]);

        $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertStatus(422);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function gateway_initialize_failure_marks_payment_failed_with_502(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => false,
                'message' => 'Invalid key',
            ], 401),
        ]);
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id]);

        $response->assertStatus(502);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('data.payment.status', 'failed');
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'status' => 'failed',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function finance_officer_can_initialize_for_any_invoice(): void
    {
        $this->fakePaystackInitialize();
        [, , , $invoice] = $this->makeParentWithInvoice(50000);
        $finance = User::factory()->create(['role' => 'finance_officer']);

        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($finance))
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk()
            ->assertJsonPath('data.payment.user_id', $finance->id);
    }

    // ------------------------------------------------------------------
    // Verify + reconciliation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function verify_success_reconciles_invoice_and_issues_receipt_once(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);

        $this->fakePaystackVerify(amountKobo: 5000000);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference]);

        $response->assertOk();
        $response->assertJsonPath('data.payment.status', 'successful');
        $response->assertJsonPath('data.invoice.status', 'paid');
        $response->assertJsonPath('data.invoice.paid_amount', '50000.00');
        $response->assertJsonPath('data.invoice.balance', '0.00');
        $this->assertNotNull($response->json('data.invoice.paid_at'));
        $this->assertNotNull($response->json('data.receipt.receipt_number'));
        $response->assertJsonPath('data.receipt.amount', '50000.00');
        $this->assertDatabaseCount('receipts', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicate_verify_and_webhook_are_idempotent(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);
        $this->fakePaystackVerify(amountKobo: 5000000);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference])
            ->assertOk();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'successful');

        // Duplicate success webhook after the fact changes nothing.
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => $reference,
                'amount' => 5000000,
                'currency' => 'NGN',
                'status' => 'success',
            ],
        ])->assertOk();

        $invoice->refresh();
        $this->assertSame('50000.00', (string) $invoice->paid_amount);
        $this->assertDatabaseCount('receipts', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verify_amount_mismatch_is_flagged_and_never_credited(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);

        // Gateway reports a different (smaller) amount than the payment.
        $this->fakePaystackVerify(amountKobo: 100000);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference]);

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('data.payment.status', 'pending');
        $response->assertJsonPath('data.receipt', null);

        $payment = Payment::where('gateway_reference', $reference)->first();
        $this->assertTrue($payment->metadata['flagged'] ?? false);
        $invoice->refresh();
        $this->assertSame('0.00', (string) $invoice->paid_amount);
        $this->assertSame('pending', $invoice->status);
        $this->assertDatabaseCount('receipts', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verify_currency_mismatch_is_rejected(): void
    {
        $this->fakeFlutterwaveInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'flutterwave', $invoice->id);

        $this->fakeFlutterwaveVerify(amount: 50000, currency: 'USD');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/flutterwave/verify', ['reference' => $reference])
            ->assertStatus(422)
            ->assertJsonPath('data.payment.status', 'pending');

        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertDatabaseCount('receipts', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function successful_payment_cannot_be_downgraded_by_later_failed_webhook(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);
        $this->fakePaystackVerify(amountKobo: 5000000);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'successful');

        $this->postPaystackWebhook([
            'event' => 'charge.failed',
            'data' => [
                'reference' => $reference,
                'amount' => 5000000,
                'currency' => 'NGN',
                'status' => 'failed',
            ],
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'gateway_reference' => $reference,
            'status' => 'successful',
        ]);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertDatabaseCount('receipts', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function gateway_pending_or_abandoned_stays_pending(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);

        $this->fakePaystackVerify(amountKobo: 5000000, status: 'abandoned');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.receipt', null);

        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function gateway_definitive_failure_marks_payment_failed(): void
    {
        $this->fakeFlutterwaveInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'flutterwave', $invoice->id);

        $this->fakeFlutterwaveVerify(amount: 50000, status: 'failed');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/flutterwave/verify', ['reference' => $reference])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'failed')
            ->assertJsonPath('data.receipt', null);

        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertDatabaseCount('receipts', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function partial_payment_then_second_payment_completes_invoice(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);

        $first = $this->initialize($token, 'paystack', $invoice->id, 20000);
        // Dynamic fake: reports each payment's own amount back.
        $this->fakePaystackVerify();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $first])
            ->assertOk()
            ->assertJsonPath('data.invoice.status', 'partial')
            ->assertJsonPath('data.invoice.balance', '30000.00')
            ->assertJsonPath('data.invoice.paid_at', null);

        $second = $this->initialize($token, 'paystack', $invoice->id);
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $second])
            ->assertOk()
            ->assertJsonPath('data.payment.amount', '30000.00')
            ->assertJsonPath('data.invoice.status', 'paid')
            ->assertJsonPath('data.invoice.balance', '0.00');

        $this->assertNotNull($response->json('data.invoice.paid_at'));
        $this->assertDatabaseCount('receipts', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verify_by_other_parent_is_forbidden_and_unknown_reference_404(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);
        [, $otherToken] = $this->makeParentWithInvoice(30000);

        $this->withHeader('Authorization', 'Bearer ' . $otherToken)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $reference])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => 'PAY-DOESNOTEXIST'])
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Webhooks
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function paystack_webhook_valid_signature_reconciles_invalid_is_401(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'paystack', $invoice->id);

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => $reference,
                'amount' => 5000000,
                'currency' => 'NGN',
                'status' => 'success',
            ],
        ];

        $this->postPaystackWebhook($payload, signature: 'deadbeef')->assertStatus(401);
        $this->assertDatabaseHas('payments', ['gateway_reference' => $reference, 'status' => 'pending']);

        $this->postPaystackWebhook($payload)->assertOk();

        $this->assertDatabaseHas('payments', ['gateway_reference' => $reference, 'status' => 'successful']);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertDatabaseCount('receipts', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function flutterwave_webhook_uses_plain_verif_hash_not_body_hmac(): void
    {
        $this->fakeFlutterwaveInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $reference = $this->initialize($token, 'flutterwave', $invoice->id);

        $payload = [
            'event' => 'charge.completed',
            'data' => [
                'tx_ref' => $reference,
                'amount' => 50000,
                'currency' => 'NGN',
                'status' => 'successful',
            ],
        ];

        // Wrong hash, and an HMAC-of-body value (the old broken scheme),
        // must both be rejected.
        $this->withHeader('verif-hash', 'wrong-hash')
            ->postJson('/api/v1/payments/flutterwave/webhook', $payload)
            ->assertStatus(401);
        $hmac = hash_hmac('sha256', json_encode($payload), (string) config('services.flutterwave.secret_key'));
        $this->withHeader('verif-hash', $hmac)
            ->postJson('/api/v1/payments/flutterwave/webhook', $payload)
            ->assertStatus(401);
        $this->assertDatabaseHas('payments', ['gateway_reference' => $reference, 'status' => 'pending']);

        $this->withHeader('verif-hash', config('services.flutterwave.webhook_secret_hash'))
            ->postJson('/api/v1/payments/flutterwave/webhook', $payload)
            ->assertOk();

        $this->assertDatabaseHas('payments', ['gateway_reference' => $reference, 'status' => 'successful']);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertDatabaseCount('receipts', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_with_unknown_reference_still_200s_on_valid_signature(): void
    {
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => 'PAY-UNKNOWN', 'amount' => 100, 'currency' => 'NGN', 'status' => 'success'],
        ])->assertOk();

        $this->withHeader('verif-hash', config('services.flutterwave.webhook_secret_hash'))
            ->postJson('/api/v1/payments/flutterwave/webhook', [
                'event' => 'charge.completed',
                'data' => ['tx_ref' => 'FLW-UNKNOWN', 'amount' => 100, 'currency' => 'NGN', 'status' => 'successful'],
            ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function missing_webhook_secret_fails_closed_with_401_not_500(): void
    {
        config(['services.paystack.secret_key' => null]);
        $this->postPaystackWebhook(['event' => 'charge.success', 'data' => []], signature: 'anything')
            ->assertStatus(401);

        config(['services.flutterwave.webhook_secret_hash' => null]);
        $this->withHeader('verif-hash', 'anything')
            ->postJson('/api/v1/payments/flutterwave/webhook', ['event' => 'charge.completed', 'data' => []])
            ->assertStatus(401);

        // Missing signature headers are also 401.
        config(['services.paystack.secret_key' => 'sk_test_phpunit']);
        $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], '{}')->assertStatus(401);
    }

    // ------------------------------------------------------------------
    // Parent + admin surfaces
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_surfaces_are_scoped_to_own_children_and_payments(): void
    {
        [$userA, $tokenA, $studentA, $invoiceA] = $this->makeParentWithInvoice(50000);
        [$userB, , $studentB, $invoiceB] = $this->makeParentWithInvoice(30000);

        foreach ([[$userA, $invoiceA, 'PAY-AAAA'], [$userB, $invoiceB, 'PAY-BBBB']] as [$user, $invoice, $ref]) {
            $payment = Payment::create([
                'user_id' => $user->id,
                'invoice_id' => $invoice->id,
                'amount' => $invoice->amount,
                'currency' => 'NGN',
                'gateway' => 'paystack',
                'gateway_reference' => $ref,
                'status' => 'successful',
                'paid_at' => now(),
                'verified_at' => now(),
            ]);
            Receipt::create([
                'payment_id' => $payment->id,
                'receipt_number' => 'RCP-' . $ref,
                'amount' => $invoice->amount,
                'issued_at' => now(),
            ]);
        }

        $headers = ['Authorization' => 'Bearer ' . $tokenA];

        $children = $this->withHeaders($headers)->getJson('/api/v1/parent/children')->assertOk();
        $this->assertCount(1, $children->json('data'));
        $this->assertSame($studentA->id, $children->json('data.0.id'));

        $invoices = $this->withHeaders($headers)->getJson('/api/v1/parent/invoices')->assertOk();
        $this->assertCount(1, $invoices->json('data'));
        $this->assertSame($invoiceA->id, $invoices->json('data.0.id'));
        $this->assertSame($studentA->id, $invoices->json('data.0.student.id'));
        $this->assertSame('50000.00', $invoices->json('data.0.balance'));

        $payments = $this->withHeaders($headers)->getJson('/api/v1/parent/payments')->assertOk();
        $this->assertCount(1, $payments->json('data'));
        $this->assertSame('PAY-AAAA', $payments->json('data.0.reference'));

        $receipts = $this->withHeaders($headers)->getJson('/api/v1/parent/receipts')->assertOk();
        $this->assertCount(1, $receipts->json('data'));
        $this->assertSame('RCP-PAY-AAAA', $receipts->json('data.0.receipt_number'));
        $this->assertSame('PAY-AAAA', $receipts->json('data.0.payment.reference'));
        $this->assertSame($invoiceA->id, $receipts->json('data.0.invoice.id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_fee_structure_crud_and_invoice_creation_from_fee_structure(): void
    {
        $admin = User::factory()->create(['role' => 'finance_officer']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];
        [, , $student] = $this->makeParentWithInvoice(1);
        $class = SchoolClass::first();

        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/fee-structures', [
            'name' => 'Tuition Term 1',
            'amount' => 75000,
            'class_id' => $class?->id,
            'due_date' => '2026-09-30',
            'is_recurring' => true,
        ])->assertCreated();
        $feeId = $created->json('data.id');
        $created->assertJsonPath('data.amount', '75000.00');

        $this->withHeaders($headers)->getJson('/api/v1/admin/fee-structures')
            ->assertOk()
            ->assertJsonPath('data.0.id', $feeId);
        $this->withHeaders($headers)->getJson("/api/v1/admin/fee-structures/{$feeId}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Tuition Term 1');

        $this->withHeaders($headers)->putJson("/api/v1/admin/fee-structures/{$feeId}", [
            'amount' => 80000,
        ])->assertOk()->assertJsonPath('data.amount', '80000.00');

        // Invoice defaults to the (updated) fee amount and due date.
        $invoice = $this->withHeaders($headers)->postJson('/api/v1/admin/invoices', [
            'student_id' => $student->id,
            'fee_structure_id' => $feeId,
        ])->assertCreated();
        $invoice->assertJsonPath('data.amount', '80000.00');
        $invoice->assertJsonPath('data.balance', '80000.00');
        $invoice->assertJsonPath('data.status', 'pending');
        $invoice->assertJsonPath('data.due_date', '2026-09-30');
        $invoice->assertJsonPath('data.student.id', $student->id);
        $invoiceId = $invoice->json('data.id');

        // Explicit amount overrides the fee structure amount.
        $this->withHeaders($headers)->postJson('/api/v1/admin/invoices', [
            'student_id' => $student->id,
            'fee_structure_id' => $feeId,
            'amount' => 60000,
        ])->assertCreated()->assertJsonPath('data.amount', '60000.00');

        // Amount is required when no fee structure is given.
        $this->withHeaders($headers)->postJson('/api/v1/admin/invoices', [
            'student_id' => $student->id,
        ])->assertStatus(422);

        // Admin invoice list: filters + pagination + balance.
        $list = $this->withHeaders($headers)
            ->getJson("/api/v1/admin/invoices?status=pending&student_id={$student->id}")
            ->assertOk();
        $this->assertSame(3, $list->json('data.total'));
        $this->assertNotNull($list->json('data.data.0.balance'));

        $this->withHeaders($headers)->getJson("/api/v1/admin/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('data.id', $invoiceId);

        // Admin payments list filters.
        Payment::create([
            'user_id' => $admin->id,
            'invoice_id' => $invoiceId,
            'amount' => 1000,
            'currency' => 'NGN',
            'gateway' => 'flutterwave',
            'gateway_reference' => 'FLW-ADMINLIST',
            'status' => 'pending',
        ]);
        $payments = $this->withHeaders($headers)
            ->getJson('/api/v1/admin/payments?gateway=flutterwave&status=pending')
            ->assertOk();
        $this->assertSame(1, $payments->json('data.total'));
        $this->assertSame($student->id, $payments->json('data.data.0.invoice.student.id'));

        // Parents cannot use the admin surface.
        [, $parentToken] = $this->makeParentWithInvoice(1000);
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/admin/invoices')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function deleting_fee_structure_with_invoices_is_blocked(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];
        [, , $student] = $this->makeParentWithInvoice(1);

        $fee = FeeStructure::create(['name' => 'PTA Levy', 'amount' => 5000]);
        Invoice::create([
            'student_id' => $student->id,
            'fee_structure_id' => $fee->id,
            'amount' => 5000,
            'status' => 'pending',
            'paid_amount' => 0,
        ]);

        $this->withHeaders($headers)->deleteJson("/api/v1/admin/fee-structures/{$fee->id}")
            ->assertStatus(422);
        $this->assertDatabaseHas('fee_structures', ['id' => $fee->id]);

        $orphan = FeeStructure::create(['name' => 'Unused', 'amount' => 1000]);
        $this->withHeaders($headers)->deleteJson("/api/v1/admin/fee-structures/{$orphan->id}")
            ->assertOk();
        $this->assertDatabaseMissing('fee_structures', ['id' => $orphan->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function payment_belongs_to_user(): void
    {
        $user = User::factory()->create();
        $payment = Payment::create([
            'user_id' => $user->id,
            'amount' => 50000,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'status' => 'pending',
        ]);

        $this->assertEquals($user->id, $payment->user->id);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array{0: User, 1: string, 2: Student, 3: Invoice} */
    private function makeParentWithInvoice(
        float $amount,
        float $paidAmount = 0,
        string $status = 'pending',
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
            'status' => $status,
            'generated_at' => now(),
            'paid_amount' => $paidAmount,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);

        return [$user, $this->createToken($user), $student, $invoice];
    }

    private function initialize(string $token, string $gateway, int $invoiceId, ?float $amount = null): string
    {
        $payload = ['invoice_id' => $invoiceId];
        if ($amount !== null) {
            $payload['amount'] = $amount;
        }

        return $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/payments/{$gateway}/initialize", $payload)
            ->assertOk()
            ->json('data.reference');
    }

    private function fakePaystackInitialize(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test123',
                    'access_code' => 'test123',
                ],
            ], 200),
        ]);
    }

    private function fakeFlutterwaveInitialize(): void
    {
        Http::fake([
            'api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'message' => 'Hosted Link',
                'data' => ['link' => 'https://checkout.flutterwave.com/test123'],
            ], 200),
        ]);
    }

    private function fakePaystackVerify(?int $amountKobo = null, string $currency = 'NGN', string $status = 'success'): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/*' => function ($request) use ($amountKobo, $currency, $status) {
                $reference = basename(parse_url($request->url(), PHP_URL_PATH));
                $amountKobo ??= (int) round(((float) Payment::where('gateway_reference', $reference)->value('amount')) * 100);

                return Http::response([
                    'status' => true,
                    'data' => [
                        'reference' => $reference,
                        'amount' => $amountKobo,
                        'currency' => $currency,
                        'status' => $status,
                    ],
                ], 200);
            },
        ]);
    }

    private function fakeFlutterwaveVerify(float $amount, string $currency = 'NGN', string $status = 'successful'): void
    {
        Http::fake([
            'api.flutterwave.com/v3/transactions/verify_by_reference*' => function ($request) use ($amount, $currency, $status) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'tx_ref' => $query['tx_ref'] ?? null,
                        'amount' => $amount,
                        'currency' => $currency,
                        'status' => $status,
                    ],
                ], 200);
            },
        ]);
    }

    private function postPaystackWebhook(array $payload, ?string $signature = null)
    {
        $raw = json_encode($payload);
        $signature ??= hash_hmac('sha512', $raw, (string) config('services.paystack.secret_key'));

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

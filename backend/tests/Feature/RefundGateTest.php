<?php

namespace Tests\Feature;

use Tests\TestCase;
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
 * REFUNDS_ENABLED gate (config/refunds.php, default OFF): while
 * disabled, no new money can leave — parent/admin refund creation,
 * approval, and retry are refused 403 — but truth recording keeps
 * working (webhooks, reject, read-only views, settings capability
 * flag). phpunit.xml enables refunds for the rest of the suite;
 * these tests flip the config explicitly. Gateway traffic is faked;
 * no real refunds ever.
 */
class RefundGateTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function config_default_is_disabled_when_env_is_unset(): void
    {
        $savedEnv = $_ENV['REFUNDS_ENABLED'] ?? null;
        $savedServer = $_SERVER['REFUNDS_ENABLED'] ?? null;
        unset($_ENV['REFUNDS_ENABLED'], $_SERVER['REFUNDS_ENABLED']);
        putenv('REFUNDS_ENABLED');

        try {
            $config = require config_path('refunds.php');
            $this->assertFalse($config['enabled']);
        } finally {
            if ($savedEnv !== null) {
                $_ENV['REFUNDS_ENABLED'] = $savedEnv;
            }
            if ($savedServer !== null) {
                $_SERVER['REFUNDS_ENABLED'] = $savedServer;
            }
            putenv('REFUNDS_ENABLED=' . ($savedEnv ?? 'true'));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function disabled_blocks_parent_and_admin_creation_approve_and_retry(): void
    {
        config(['refunds.enabled' => false]);
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        // Parent create.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 10000,
                'reason' => 'Child withdrew before term started.',
            ])->assertForbidden()
            ->assertJsonPath('message', 'Refunds are currently disabled.');

        // Admin create.
        $this->withHeaders($adminHeaders)
            ->postJson('/api/v1/admin/refunds', [
                'payment_id' => $payment->id,
                'amount' => 10000,
                'reason' => 'Agreed with parent offline.',
            ])->assertForbidden()
            ->assertJsonPath('message', 'Refunds are currently disabled.');

        $this->assertSame(0, Refund::count());

        // Pre-existing requested refund (e.g. system-created excess
        // record) cannot be approved/issued while gated off, and no
        // gateway call is attempted.
        Http::fake();
        $requested = $this->makeRefund($payment, Refund::STATUS_REQUESTED, 10000);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$requested->id}/approve")
            ->assertForbidden()
            ->assertJsonPath('message', 'Refunds are currently disabled.');
        $this->assertSame(Refund::STATUS_REQUESTED, $requested->fresh()->status);

        // Failed refund cannot be retried while gated off.
        $failed = $this->makeRefund($payment, Refund::STATUS_FAILED, 5000);
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$failed->id}/retry")
            ->assertForbidden()
            ->assertJsonPath('message', 'Refunds are currently disabled.');
        $this->assertSame(Refund::STATUS_FAILED, $failed->fresh()->status);

        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function disabled_keeps_read_only_views_reject_and_settings_flag(): void
    {
        config(['refunds.enabled' => false]);
        [$user, $token, , , $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();
        $refund = $this->makeRefund($payment, Refund::STATUS_REQUESTED, 10000, $user->id);

        // Read-only: parent + admin list/detail.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/parent/refunds')->assertOk()
            ->assertJsonPath('data.0.id', $refund->id);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/parent/refunds/{$refund->id}")->assertOk();
        $this->withHeaders($adminHeaders)
            ->getJson('/api/v1/admin/refunds')->assertOk();
        $this->withHeaders($adminHeaders)
            ->getJson("/api/v1/admin/refunds/{$refund->id}")->assertOk();

        // Reject moves no money and stays available.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refund->id}/reject", [
                'reason' => 'Refunds are paused; contact the school office.',
            ])->assertOk()->assertJsonPath('data.status', 'rejected');

        // Capability flag is exposed for the frontend.
        $this->getJson('/api/v1/settings/school')->assertOk()
            ->assertJsonPath('data.refunds_enabled', false);

        config(['refunds.enabled' => true]);
        $this->getJson('/api/v1/settings/school')->assertOk()
            ->assertJsonPath('data.refunds_enabled', true);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function disabled_still_records_gateway_webhook_truth(): void
    {
        config(['refunds.enabled' => false]);
        [, , , $invoice, $payment] = $this->makePaidPayment(50000);

        // A refund issued before the gate was turned off.
        $refund = $this->makeRefund($payment, Refund::STATUS_PROCESSING, 20000);
        $refund->update(['gateway_refund_reference' => '557']);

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

        $this->assertSame('processed', $refund->fresh()->status);
        $this->assertSame('30000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('20000.00', (string) $payment->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function enabled_restores_creation_and_approval(): void
    {
        config(['refunds.enabled' => true]);
        $this->fakePaystackRefund('pending', refundId: 558);
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $adminHeaders = $this->adminHeaders();

        $refundId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 10000,
                'reason' => 'Child withdrew before term started.',
            ])->assertCreated()->json('data.id');

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processing');
    }

    // ------------------------------------------------------------------
    // Helpers (mirrors RefundsTest fixtures)
    // ------------------------------------------------------------------

    private function makeRefund(
        Payment $payment,
        string $status,
        float $amount,
        ?int $requestedBy = null,
    ): Refund {
        return Refund::create([
            'payment_id' => $payment->id,
            'invoice_id' => $payment->invoice_id,
            'requested_by' => $requestedBy ?? $payment->user_id,
            'amount' => $amount,
            'currency' => 'NGN',
            'reason' => 'Gate test refund.',
            'status' => $status,
            'gateway' => 'paystack',
        ]);
    }

    /** @return array{0: User, 1: string, 2: Student, 3: Invoice, 4: Payment, 5: Receipt} */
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
        ]);
        $receipt = Receipt::create([
            'payment_id' => $payment->id,
            'receipt_number' => 'RCP-' . strtoupper(Str::random(10)),
            'amount' => $amount,
            'issued_at' => now(),
        ]);

        return [$user, $this->createToken($user), $student, $invoice, $payment, $receipt];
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

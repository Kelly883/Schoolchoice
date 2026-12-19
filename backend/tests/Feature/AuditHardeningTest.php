<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the audit P0/P1 backend findings. All gateway
 * traffic is Http::fake'd, all mail is Mail::fake'd; no real charges,
 * refunds or emails.
 */
class AuditHardeningTest extends TestCase
{
    // ------------------------------------------------------------------
    // Proxies / throttling
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function spoofed_x_forwarded_for_does_not_bypass_login_throttle(): void
    {
        User::factory()->create([
            'email' => 'victim@example.com',
            'password' => Hash::make('correct-password-1'),
            'role' => 'parent',
        ]);

        $statuses = [];
        for ($i = 1; $i <= 12; $i++) {
            // Rotating spoofed client IPs: with no trusted proxies these
            // headers are ignored, and the per-email limiter also caps.
            $response = $this->withHeader('X-Forwarded-For', "203.0.113.{$i}")
                ->postJson('/api/v1/auth/login', [
                    'email' => 'victim@example.com',
                    'password' => 'wrong-password-1',
                ]);
            $statuses[] = $response->status();
        }

        $this->assertContains(429, $statuses, 'Login throttle never tripped: ' . implode(',', $statuses));
        $this->assertSame(429, end($statuses));
    }

    // ------------------------------------------------------------------
    // Parent directory leak
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_cannot_list_parent_directory_but_admin_can(): void
    {
        [, $parentToken] = $this->makeParentWithInvoice(50000);
        $admin = User::factory()->create(['role' => 'school_admin']);
        $adminToken = $this->createToken($admin);

        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/messages/parents')
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/v1/admin/messages/parents')
            ->assertOk();
    }

    // ------------------------------------------------------------------
    // Overpayment / reservation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function second_live_checkout_cannot_reserve_the_same_balance(): void
    {
        $this->fakePaystackInitialize();
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = ['Authorization' => 'Bearer ' . $token];

        $this->withHeaders($headers + ['Idempotency-Key' => 'attempt-a'])
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();

        // A different checkout for the full (already reserved) balance
        // must be refused, not created.
        $this->withHeaders($headers + ['Idempotency-Key' => 'attempt-b'])
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertStatus(422);

        $this->assertDatabaseCount('payments', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function two_settling_checkouts_cannot_over_credit_invoice_and_excess_is_flagged(): void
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

        $invoice->refresh();
        $this->assertSame('50000.00', (string) $invoice->paid_amount);
        $this->assertSame('paid', $invoice->status);

        $second->refresh();
        $this->assertSame('successful', $second->status);
        $this->assertSame('50000.00', (string) $second->overpayment_amount);
        $this->assertSame('overpayment', $second->reconciliation_flag);

        // Excess auto-creates a refund request for admin approval.
        $refund = Refund::where('payment_id', $second->id)->first();
        $this->assertNotNull($refund);
        $this->assertSame('50000.00', (string) $refund->amount);
        $this->assertSame(Refund::STATUS_REQUESTED, $refund->status);

        // Admin payments list exposes the flag.
        $admin = User::factory()->create(['role' => 'finance_officer']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($admin))
            ->getJson('/api/v1/admin/payments?flagged=1')
            ->assertOk()
            ->assertJsonPath('data.data.0.reconciliation_flag', 'overpayment')
            ->assertJsonPath('data.data.0.overpayment_amount', '50000.00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function stale_checkout_verified_after_settlement_flags_excess(): void
    {
        [$user, $token, , $invoice] = $this->makeParentWithInvoice(50000, 50000, 'paid');
        $payment = $this->makePendingPayment($user, $invoice, 50000);
        $payment->forceFill(['created_at' => now()->subDays(3)])->save();

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => $payment->gateway_reference,
                    'amount' => 5000000,
                    'currency' => 'NGN',
                    'status' => 'success',
                ],
            ], 200),
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/verify', ['reference' => $payment->gateway_reference])
            ->assertOk()
            ->assertJsonPath('data.payment.overpayment_amount', '50000.00')
            ->assertJsonPath('data.invoice.paid_amount', '50000.00');

        $this->assertDatabaseHas('refunds', [
            'payment_id' => $payment->id,
            'amount' => '50000.00',
            'status' => Refund::STATUS_REQUESTED,
        ]);
    }

    // ------------------------------------------------------------------
    // Silent money loss / reconciliation records
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function unknown_reference_success_webhook_creates_flagged_reconciliation(): void
    {
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => 'PAY-UNKNOWNREF1234',
                'amount' => 1234500,
                'currency' => 'NGN',
                'status' => 'success',
            ],
        ])->assertOk();

        $record = PaymentReconciliation::where('gateway_reference', 'PAY-UNKNOWNREF1234')->first();
        $this->assertNotNull($record);
        $this->assertSame('flagged', $record->status);
        $this->assertSame('unknown_reference', $record->reason);
        $this->assertSame('12345.00', (string) $record->amount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.reconciliation_flagged']);

        // Admin-visible list endpoint.
        $admin = User::factory()->create(['role' => 'finance_officer']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($admin))
            ->getJson('/api/v1/admin/payment-reconciliations')
            ->assertOk()
            ->assertJsonPath('data.data.0.gateway_reference', 'PAY-UNKNOWNREF1234')
            ->assertJsonPath('data.data.0.status', 'flagged');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function success_webhook_for_failed_payment_is_flagged_not_credited(): void
    {
        [$user, , , $invoice] = $this->makeParentWithInvoice(50000);
        $payment = $this->makePendingPayment($user, $invoice, 50000);
        $payment->update(['status' => 'failed']);

        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => $payment->gateway_reference,
                'amount' => 5000000,
                'currency' => 'NGN',
                'status' => 'success',
            ],
        ])->assertOk();

        $payment->refresh();
        $this->assertSame('failed', $payment->status);
        $this->assertSame('success_for_failed_payment', $payment->reconciliation_flag);
        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertDatabaseHas('payment_reconciliations', [
            'payment_id' => $payment->id,
            'reason' => 'success_for_failed_payment',
            'status' => 'flagged',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function idempotency_retry_keeps_previous_reference_resolvable(): void
    {
        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => 'retry-me-1',
        ];

        // First initialize fails at the gateway.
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
        $this->assertNotEmpty($oldReference);

        $retried = $this->withHeaders($headers)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertOk();
        $newReference = $retried->json('data.reference');
        $this->assertNotSame($oldReference, $newReference);
        $this->assertDatabaseCount('payments', 1);

        // A late success webhook for the OLD reference still resolves
        // to the payment and credits the invoice exactly once.
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => $oldReference,
                'amount' => 5000000,
                'currency' => 'NGN',
                'status' => 'success',
            ],
        ])->assertOk();

        $payment = Payment::first();
        $this->assertSame('successful', $payment->status);
        $this->assertContains($oldReference, $payment->previous_gateway_references);
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);
    }

    // ------------------------------------------------------------------
    // Refund double-issue / mismatch
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_retry_issues_exactly_one_gateway_refund(): void
    {
        // Sequential simulation of concurrent retries: the first retry
        // claims the refund (approved -> processing); a second retry
        // must be refused without another gateway call. True parallel
        // requests serialize on the same claim status + attempts token.
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update(['status' => Refund::STATUS_FAILED, 'attempts' => 1]);

        $this->fakePaystackRefund('pending', 777001);
        $admin = $this->adminHeaders();

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.gateway_refund_reference', '777001');

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);

        $posts = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->method() === 'POST'
                && str_contains($pair[0]->url(), 'api.paystack.co/refund'));
        $this->assertCount(1, $posts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_retry_blocked_when_proof_of_absence_is_incomplete(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        // Previous attempt outcome unknown.
        Refund::whereKey($refundId)->update(['status' => Refund::STATUS_APPROVED, 'attempts' => 1]);

        Http::fake([
            'api.paystack.co/refund*' => function ($request) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
                if (($query['page'] ?? '1') === '2') {
                    return Http::response(['status' => false], 500);
                }

                return Http::response([
                    'status' => true,
                    'data' => [],
                    'meta' => ['pageCount' => 2],
                ], 200);
            },
        ]);

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/refunds/{$refundId}/retry")
            ->assertStatus(409);

        $posts = collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST');
        $this->assertCount(0, $posts, 'Retry issued a gateway refund without definitive proof of absence.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_mismatch_parks_with_cap_reserved_until_admin_accepts_gateway_amount(): void
    {
        [, $token, , $invoice, $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);

        // Gateway refunds a different (smaller) amount, processed.
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 777002, 'amount' => 1500000, 'status' => 'processed'],
            ], 200),
        ]);

        $admin = $this->adminHeaders();
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertStatus(502);

        $refund = Refund::find($refundId);
        $this->assertSame(Refund::STATUS_PROCESSING, $refund->status);
        $this->assertSame('15000.00', (string) $refund->gateway_amount);
        // Accounting not applied yet.
        $this->assertSame('50000.00', (string) $invoice->fresh()->paid_amount);

        // Cap still reserved: only 30000 remains refundable.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 35000,
                'reason' => 'Trying to over-claim while mismatch is parked.',
            ])
            ->assertStatus(422);

        // Admin accepts the gateway amount: accounting adjusts to 15000.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'accept_gateway_amount',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.amount', '15000.00')
            ->assertJsonPath('data.resolution', 'accepted_gateway_amount');

        $this->assertSame('35000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('15000.00', (string) $payment->fresh()->refunded_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_mismatch_mark_failed_requires_explicit_proof(): void
    {
        [, $token, , , $payment] = $this->makePaidPayment(50000);
        $refundId = $this->requestRefund($token, $payment->id, 20000);
        Refund::whereKey($refundId)->update([
            'status' => Refund::STATUS_PROCESSING,
            'gateway_amount' => 15000,
            'attempts' => 1,
        ]);

        $admin = $this->adminHeaders();

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
            ])
            ->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($refundId)->status);

        // Boolean alone is not proof: a proof_reference is required.
        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
                'proof_confirmed' => true,
            ])
            ->assertStatus(422);
        $this->assertSame(Refund::STATUS_PROCESSING, Refund::find($refundId)->status);

        $this->withHeaders($admin)
            ->postJson("/api/v1/admin/refunds/{$refundId}/resolve-mismatch", [
                'action' => 'mark_failed',
                'proof_confirmed' => true,
                'proof_reference' => 'Paystack dashboard: no refund for this transaction',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.resolution', 'marked_failed_with_proof');

        // Cap released only now: the full amount is refundable again.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 50000,
                'reason' => 'Full refund after proven failure.',
            ])
            ->assertCreated();
    }

    // ------------------------------------------------------------------
    // Seeder / email normalization
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function reseed_never_resets_existing_admin_password(): void
    {
        $_SERVER['ADMIN_EMAIL'] = 'boss@example.com';
        $_SERVER['ADMIN_PASSWORD'] = 'first-admin-password';
        $_ENV['ADMIN_EMAIL'] = 'boss@example.com';
        $_ENV['ADMIN_PASSWORD'] = 'first-admin-password';

        try {
            (new DatabaseSeeder())->run();
            $admin = User::where('email', 'boss@example.com')->first();
            $this->assertNotNull($admin);
            $this->assertTrue(Hash::check('first-admin-password', $admin->password));

            // Admin changes password; environment still has a (different)
            // ADMIN_PASSWORD; reseeding must not touch the account.
            $admin->update(['password' => Hash::make('changed-by-admin-1')]);
            $hashBefore = $admin->fresh()->password;

            $_SERVER['ADMIN_PASSWORD'] = 'attacker-known-password';
            $_ENV['ADMIN_PASSWORD'] = 'attacker-known-password';
            (new DatabaseSeeder())->run();

            $this->assertSame($hashBefore, $admin->fresh()->password);
            $this->assertTrue(Hash::check('changed-by-admin-1', $admin->fresh()->password));
        } finally {
            $_SERVER['ADMIN_EMAIL'] = '';
            $_SERVER['ADMIN_PASSWORD'] = '';
            $_ENV['ADMIN_EMAIL'] = '';
            $_ENV['ADMIN_PASSWORD'] = '';
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function mixed_case_teacher_can_log_in_and_duplicate_normalized_email_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Find the teachers route prefix from the feature routes.
        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Mixed Case',
            'email' => 'Mixed.Teacher@Example.COM',
            'password' => 'teacher-password-1',
        ]);
        $created->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'mixed.teacher@example.com', 'role' => 'teacher']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'MIXED.TEACHER@example.com',
            'password' => 'teacher-password-1',
        ])->assertOk();

        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Duplicate',
            'email' => 'mixed.teacher@EXAMPLE.com',
            'password' => 'teacher-password-2',
        ])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Account disablement
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function disabled_account_cannot_log_in_and_sessions_are_revoked(): void
    {
        [$user, $token] = $this->makeParentWithInvoice(50000);
        $user->update(['password' => Hash::make('parent-password-1')]);

        $admin = User::factory()->create(['role' => 'school_admin']);
        $adminHeaders = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/disable")
            ->assertOk()
            ->assertJsonPath('data.status', 'disabled');

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'parent-password-1',
        ])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_DISABLED');

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/enable")
            ->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'parent-password-1',
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_cannot_disable_self_or_last_super_admin(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($super)];

        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/users/{$super->id}/disable")
            ->assertStatus(422);

        $otherSuper = User::factory()->create(['role' => 'super_admin']);
        $schoolAdmin = User::factory()->create(['role' => 'school_admin']);
        $schoolHeaders = ['Authorization' => 'Bearer ' . $this->createToken($schoolAdmin)];

        // A school_admin can never disable a super_admin (final audit).
        $this->withHeaders($schoolHeaders)
            ->postJson("/api/v1/admin/users/{$otherSuper->id}/disable")
            ->assertForbidden();

        // Two active super admins: a super_admin disabling one is allowed...
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/users/{$otherSuper->id}/disable")
            ->assertOk();

        // The last-super-admin guard remains as defense in depth; via
        // the API a super_admin actor always remains active, and a
        // school_admin is forbidden above, so it cannot be reached
        // by disabling the final super admin from outside.
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_deactivation_disables_linked_user_account(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Soon Inactive',
            'email' => 'inactive.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertCreated();
        $teacherId = $created->json('data.id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/teachers/{$teacherId}", ['status' => 'inactive'])
            ->assertOk();

        $user = User::where('email', 'inactive.teacher@example.com')->first();
        $this->assertSame('disabled', $user->status);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'inactive.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Queued mail / scheduler / health / perf
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function verification_and_reset_mails_are_queued(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Queued Parent',
            'email' => 'queued@example.com',
            'password' => 'queued-password-1',
            'password_confirmation' => 'queued-password-1',
        ])->assertCreated();
        Mail::assertQueued(VerifyEmailMail::class);

        $user = User::factory()->create(['role' => 'parent']);
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])->assertOk();
        Mail::assertQueued(ResetPasswordMail::class);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function scheduler_has_prune_and_refresh_tasks(): void
    {
        $names = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->map(fn ($event) => $event->description)
            ->all();

        $this->assertContains('prune-expired-sessions-and-tokens', $names);
        $this->assertContains('prune-audit-logs', $names);
        // Sweeps are dispatched as queued jobs for the worker (the
        // scheduler holds no gateway secrets); see
        // SchedulerHealthFixTest for dispatch assertions.
        $this->assertContains('refresh-stale-payments', $names);
        $this->assertContains('refresh-stale-refunds', $names);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_reports_degraded_not_500_when_redis_is_down(): void
    {
        config([
            'cache.default' => 'redis',
            'cache.limiter' => 'array',
            'database.redis.default.host' => '127.0.0.1',
            'database.redis.default.port' => 6399,
        ]);

        // Any failed check is 503 degraded (never a degraded 200).
        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('database', 'ok')
            ->assertJsonPath('checks.redis', 'unavailable')
            ->assertJsonPath('checks.storage', 'ok');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function message_inbox_query_count_is_bounded(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $token = $this->createToken($admin);

        for ($t = 0; $t < 6; $t++) {
            $parent = User::factory()->create(['role' => 'parent']);
            $root = Message::create([
                'sender_id' => $parent->id,
                'recipient_id' => $admin->id,
                'subject' => "Thread {$t}",
                'body' => 'Root body',
            ]);
            $root->update(['thread_id' => $root->id]);
            for ($r = 0; $r < 4; $r++) {
                Message::create([
                    'sender_id' => $admin->id,
                    'recipient_id' => $parent->id,
                    'subject' => "Thread {$t}",
                    'body' => "Reply {$r}",
                    'parent_id' => $root->id,
                    'thread_id' => $root->id,
                ]);
            }
        }

        DB::enableQueryLog();
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/messages')
            ->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(6, $response->json('data'));
        $this->assertSame(5, $response->json('data.0.message_count'));
        // Constant-ish: auth + roots + eager loads + one aggregate +
        // last messages. Per-thread queries would be 6x that.
        $this->assertLessThanOrEqual(12, $queryCount, "Inbox used {$queryCount} queries");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function bearer_last_activity_is_not_written_on_every_request(): void
    {
        $user = User::factory()->create(['role' => 'parent']);
        $token = $this->createToken($user);
        $recent = now()->subSeconds(30);
        Session::where('user_id', $user->id)->update(['last_activity_at' => $recent]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $this->assertSame(
            $recent->format('Y-m-d H:i:s'),
            Session::where('user_id', $user->id)->first()->last_activity_at->format('Y-m-d H:i:s'),
        );

        $stale = now()->subSeconds(120);
        Session::where('user_id', $user->id)->update(['last_activity_at' => $stale]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $this->assertTrue(
            Session::where('user_id', $user->id)->first()->last_activity_at->gt($stale),
        );
    }

    // ------------------------------------------------------------------
    // P2 validation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function password_policy_and_amount_ceiling_are_enforced(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Short Password',
            'email' => 'short@example.com',
            'password' => '123456789',
            'password_confirmation' => '123456789',
        ])->assertStatus(422);

        $long = str_repeat('a', 73);
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Long Password',
            'email' => 'long@example.com',
            'password' => $long,
            'password_confirmation' => $long,
        ])->assertStatus(422);

        [, $token, , $invoice] = $this->makeParentWithInvoice(50000);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payments/paystack/initialize', [
                'invoice_id' => $invoice->id,
                'amount' => 100000000,
            ])
            ->assertStatus(422);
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
    private function makePaidPayment(float $amount): array
    {
        [$user, $token, $student, $invoice] = $this->makeParentWithInvoice($amount, $amount, 'paid');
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
        Http::fake([
            'api.paystack.co/refund*' => function ($request) use ($status, $refundId) {
                if ($request->method() === 'GET') {
                    // Retry proof-of-absence: complete empty list.
                    return Http::response([
                        'status' => true, 'data' => [], 'meta' => ['pageCount' => 1],
                    ], 200);
                }

                return Http::response([
                    'status' => true,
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

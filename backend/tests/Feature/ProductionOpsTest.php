<?php

namespace Tests\Feature;

use App\Features\Monitoring\Services\ErrorReporter;
use App\Jobs\SendMonitoringWebhookJob;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Production-ops chunk: session metadata + refresh cap, admin
 * enquiries, admin receipts, monitoring webhook + client errors,
 * admin:recover, S3 disk switch config.
 */
class ProductionOpsTest extends TestCase
{
    private function makeUser(string $role, array $overrides = []): User
    {
        return User::create([
            'name' => ucfirst(str_replace('_', ' ', $role)),
            'email' => $role . '-' . Str::random(6) . '@example.com',
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
            ...$overrides,
        ]);
    }

    private function tokenFor(User $user, array $sessionOverrides = []): string
    {
        $token = Str::random(64);
        $session = Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(480),
        ]);
        if ($sessionOverrides !== []) {
            DB::table('sessions')->where('id', $session->id)->update($sessionOverrides);
        }

        return $token;
    }

    private function headers(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    // ------------------------------------------------------------------
    // 1. Session metadata + refresh correctness
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function login_me_and_refresh_include_session_metadata(): void
    {
        $user = $this->makeUser('parent');

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk();

        $login->assertJsonStructure([
            'success', 'token', 'user',
            'session' => ['idle_timeout_minutes', 'absolute_expires_at', 'idle_expires_at', 'server_time'],
        ]);
        $this->assertSame(30, $login->json('session.idle_timeout_minutes'));

        $serverTime = Carbon::parse($login->json('session.server_time'));
        $this->assertEqualsWithDelta(
            30 * 60,
            $serverTime->diffInSeconds(Carbon::parse($login->json('session.idle_expires_at'))),
            2,
        );
        $this->assertEqualsWithDelta(
            480 * 60,
            $serverTime->diffInSeconds(Carbon::parse($login->json('session.absolute_expires_at'))),
            2,
        );

        $token = $login->json('token');

        $me = $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/auth/me')->assertOk();
        $me->assertJsonStructure([
            'success', 'user',
            'session' => ['idle_timeout_minutes', 'absolute_expires_at', 'idle_expires_at', 'server_time'],
        ]);
        $this->assertSame(
            $login->json('session.absolute_expires_at'),
            $me->json('session.absolute_expires_at'),
        );

        $refresh = $this->withHeaders($this->headers($token))
            ->postJson('/api/v1/auth/refresh')->assertOk();
        $refresh->assertJsonStructure([
            'success', 'token', 'user',
            'session' => ['idle_timeout_minutes', 'absolute_expires_at', 'idle_expires_at', 'server_time'],
        ]);
        $this->assertSame($token, $refresh->json('token'));
        $this->assertSame(
            $login->json('session.absolute_expires_at'),
            $refresh->json('session.absolute_expires_at'),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refresh_never_extends_beyond_absolute_cap(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00'));
        $user = $this->makeUser('school_admin');
        // Session created 470 minutes ago; legacy refresh had pushed
        // expires_at far beyond the cap.
        $token = $this->tokenFor($user, [
            'created_at' => now()->subMinutes(470),
            'last_activity_at' => now()->subMinute(),
            'expires_at' => now()->addMinutes(480),
        ]);

        $refresh = $this->withHeaders($this->headers($token))
            ->postJson('/api/v1/auth/refresh')->assertOk();

        $cap = now()->addMinutes(10);
        $this->assertSame(
            $cap->toIso8601String(),
            $refresh->json('session.absolute_expires_at'),
        );
        // Idle deadline is clamped to the cap, not now + 30.
        $this->assertSame(
            $cap->toIso8601String(),
            $refresh->json('session.idle_expires_at'),
        );
        // Stored expiry is pinned back to the cap.
        $this->assertSame(
            $cap->format('Y-m-d H:i:s'),
            Carbon::parse(Session::first()->expires_at)->format('Y-m-d H:i:s'),
        );

        // Past the cap the session is dead even though it was active.
        $this->travelTo(now()->addMinutes(11));
        $this->withHeaders($this->headers($token))
            ->postJson('/api/v1/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SESSION_EXPIRED');
        $this->assertDatabaseCount('sessions', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function idle_deadline_comes_from_last_activity(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00'));
        $user = $this->makeUser('parent');
        $token = $this->tokenFor($user, [
            'created_at' => now()->subMinutes(20),
            'last_activity_at' => now()->subSeconds(30),
            'expires_at' => now()->addMinutes(460),
        ]);

        $me = $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/auth/me')->assertOk();

        $this->assertSame(
            now()->subSeconds(30)->addMinutes(30)->toIso8601String(),
            $me->json('session.idle_expires_at'),
        );
        $this->assertSame(
            now()->subMinutes(20)->addMinutes(480)->toIso8601String(),
            $me->json('session.absolute_expires_at'),
        );

        // 30m31s after last activity: idle-expired (exact deadline,
        // not truncated minutes).
        DB::table('sessions')->update(['last_activity_at' => now()->subMinutes(30)->subSeconds(31)]);
        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SESSION_EXPIRED');
    }

    // ------------------------------------------------------------------
    // 2. Admin enquiries
    // ------------------------------------------------------------------

    private function makeEnquiry(array $overrides = []): ContactMessage
    {
        return ContactMessage::create([
            'name' => 'Ada Parent',
            'email' => 'ada@example.com',
            'phone' => '08030000000',
            'subject' => 'Admissions enquiry',
            'message' => 'Please send fee details.',
            'status' => 'new',
            'ip_address' => '127.0.0.1',
            ...$overrides,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_enquiries_list_search_filter_paginate_and_rbac(): void
    {
        $this->makeEnquiry();
        $this->makeEnquiry(['name' => 'Bola', 'email' => 'bola@example.com', 'subject' => 'Transport', 'status' => 'read']);
        $this->makeEnquiry(['name' => 'Chidi', 'email' => 'chidi@example.com', 'subject' => 'Fees', 'status' => 'archived']);

        foreach (['super_admin', 'school_admin', 'admissions_officer'] as $role) {
            $token = $this->tokenFor($this->makeUser($role));
            $this->withHeaders($this->headers($token))
                ->getJson('/api/v1/admin/enquiries')
                ->assertOk()
                ->assertJsonPath('data.total', 3);
        }

        foreach (['parent', 'teacher', 'finance_officer', 'student'] as $role) {
            $token = $this->tokenFor($this->makeUser($role));
            $this->withHeaders($this->headers($token))
                ->getJson('/api/v1/admin/enquiries')
                ->assertForbidden();
        }
        $this->flushHeaders();
        $this->getJson('/api/v1/admin/enquiries')->assertUnauthorized();

        $token = $this->tokenFor($this->makeUser('admissions_officer'));

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/enquiries?status=new')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.email', 'ada@example.com');

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/enquiries?search=transport')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Bola');

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/enquiries?search=CHIDI@EXAMPLE')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $page = $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/enquiries?per_page=2&page=2')
            ->assertOk();
        $this->assertCount(1, $page->json('data.data'));
        $this->assertSame(2, $page->json('data.current_page'));

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/enquiries?status=bogus')
            ->assertUnprocessable();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_enquiry_show_and_audited_status_update(): void
    {
        $enquiry = $this->makeEnquiry();
        $officer = $this->makeUser('admissions_officer');
        $token = $this->tokenFor($officer);

        $this->withHeaders($this->headers($token))
            ->getJson("/api/v1/admin/enquiries/{$enquiry->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $enquiry->id)
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.message', 'Please send fee details.');

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/enquiries/999999')
            ->assertNotFound();

        $this->withHeaders($this->headers($token))
            ->patchJson("/api/v1/admin/enquiries/{$enquiry->id}", ['status' => 'replied'])
            ->assertOk()
            ->assertJsonPath('data.status', 'replied');

        $audit = AuditLog::where('action', 'enquiry.status_changed')->first();
        $this->assertNotNull($audit);
        $this->assertSame($officer->id, $audit->user_id);
        $this->assertSame(['status' => 'new'], $audit->old_values);
        $this->assertSame(['status' => 'replied'], $audit->new_values);

        $this->withHeaders($this->headers($token))
            ->patchJson("/api/v1/admin/enquiries/{$enquiry->id}", ['status' => 'bogus'])
            ->assertUnprocessable();
        $this->assertSame('replied', $enquiry->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function contact_submit_notifies_admins_and_admissions_officers_once(): void
    {
        $admin = $this->makeUser('school_admin');
        $super = $this->makeUser('super_admin');
        $officer = $this->makeUser('admissions_officer');
        $finance = $this->makeUser('finance_officer');
        $disabled = $this->makeUser('school_admin', ['status' => 'disabled']);

        $this->postJson('/api/v1/contact', [
            'name' => 'New Parent',
            'email' => 'newparent@example.com',
            'subject' => 'School tour',
            'message' => 'Can we visit on Friday?',
        ])->assertCreated();

        foreach ([$admin, $super, $officer] as $user) {
            $notification = Notification::where('user_id', $user->id)
                ->where('type', 'contact_enquiry')->first();
            $this->assertNotNull($notification, "no notification for {$user->role}");
            $this->assertSame('messages', $notification->category);
            $this->assertSame('/admin/enquiries', $notification->action_url);
            $this->assertTrue((bool) $notification->in_app_visible);
        }
        $this->assertSame(0, Notification::where('user_id', $finance->id)->count());
        $this->assertSame(0, Notification::where('user_id', $disabled->id)->count());

        // Dedupe: re-running delivery for the same enquiry is a no-op.
        $enquiry = ContactMessage::first();
        app(\App\Features\Notifications\Services\NotificationService::class)
            ->contactEnquiryReceived($enquiry);
        $this->assertSame(3, Notification::where('type', 'contact_enquiry')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_dashboard_reports_new_enquiries_count(): void
    {
        $this->makeEnquiry();
        $this->makeEnquiry(['status' => 'new', 'email' => 'b@example.com']);
        $this->makeEnquiry(['status' => 'read', 'email' => 'c@example.com']);

        $token = $this->tokenFor($this->makeUser('school_admin'));
        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.new_enquiries', 2);
    }

    // ------------------------------------------------------------------
    // 3. Admin receipts
    // ------------------------------------------------------------------

    private function makeReceipt(array $receiptOverrides = [], array $paymentOverrides = []): Receipt
    {
        $payer = $this->makeUser('parent', ['name' => 'Payer Parent']);
        $student = Student::create([
            'admission_number' => 'ADM-' . Str::random(5),
            'first_name' => 'Kid',
            'last_name' => 'Example',
            'date_of_birth' => '2015-01-01',
            'gender' => 'female',
            'status' => 'active',
        ]);
        $invoice = Invoice::create([
            'student_id' => $student->id,
            'description' => 'Term fees',
            'amount' => 50000,
            'status' => 'paid',
            'paid_amount' => 50000,
        ]);
        $payment = Payment::create([
            'user_id' => $payer->id,
            'invoice_id' => $invoice->id,
            'amount' => 50000,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'gateway_reference' => 'PAY-' . Str::random(6),
            'status' => 'successful',
            'paid_at' => now(),
            ...$paymentOverrides,
        ]);

        return Receipt::create([
            'payment_id' => $payment->id,
            'receipt_number' => 'RCP-' . Str::random(6),
            'amount' => 50000,
            'issued_at' => now(),
            ...$receiptOverrides,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_receipts_list_filter_search_and_rbac(): void
    {
        $valid = $this->makeReceipt(['receipt_number' => 'RCP-VALID1']);
        $voided = $this->makeReceipt([
            'receipt_number' => 'RCP-VOIDED1',
            'voided_at' => now(),
            'void_reason' => 'Refunded in full',
            'issued_at' => now()->subDays(10),
        ]);

        foreach (['super_admin', 'school_admin', 'finance_officer'] as $role) {
            $token = $this->tokenFor($this->makeUser($role));
            $this->withHeaders($this->headers($token))
                ->getJson('/api/v1/admin/receipts')
                ->assertOk()
                ->assertJsonPath('data.total', 2);
        }
        foreach (['parent', 'admissions_officer', 'teacher'] as $role) {
            $token = $this->tokenFor($this->makeUser($role));
            $this->withHeaders($this->headers($token))
                ->getJson('/api/v1/admin/receipts')
                ->assertForbidden();
        }

        $token = $this->tokenFor($this->makeUser('finance_officer'));

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/receipts?status=voided')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $voided->id)
            ->assertJsonPath('data.data.0.status', 'voided');

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/receipts?status=valid&search=RCP-VALID')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $valid->id)
            ->assertJsonPath('data.data.0.amount', '50000.00')
            ->assertJsonPath('data.data.0.payer_name', 'Payer Parent')
            ->assertJsonPath('data.data.0.student_name', 'Kid Example');

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/receipts?search=' . $valid->payment->gateway_reference)
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/receipts?date_from=' . now()->subDay()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->withHeaders($this->headers($token))
            ->getJson("/api/v1/admin/receipts/{$valid->id}")
            ->assertOk()
            ->assertJsonPath('data.receipt_number', 'RCP-VALID1')
            ->assertJsonPath('data.payment.gateway_reference', $valid->payment->gateway_reference);

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/receipts/999999')
            ->assertNotFound();

        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/admin/receipts?status=bogus')
            ->assertUnprocessable();
    }

    // ------------------------------------------------------------------
    // 4. Monitoring / client errors / health
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function error_reporter_is_off_by_default_and_dedupes_when_on(): void
    {
        Queue::fake();
        $reporter = app(ErrorReporter::class);

        // Default config: disabled, no URL -> no-op.
        $reporter->report(new \RuntimeException('boom for user@example.com'));
        Queue::assertNothingPushed();

        config([
            'monitoring.enabled' => true,
            'monitoring.webhook_url' => 'https://hooks.example.com/errors',
        ]);

        $e = new \RuntimeException('boom for user@example.com token=abc123');
        $reporter->report($e, [
            'path' => '/api/v1/admin/dashboard',
            'password' => 'hunter2',
            'nested' => ['api_key' => 'sk-live', 'email' => 'a@b.com', 'status' => 500],
        ]);
        // Same fingerprint inside the dedupe window: not re-queued.
        $reporter->report($e);

        Queue::assertPushed(SendMonitoringWebhookJob::class, 1);
        Queue::assertPushed(SendMonitoringWebhookJob::class, function ($job) {
            $payload = (function () {
                return $this->payload;
            })->call($job);

            $this->assertSame('server_error', $payload['event']);
            $this->assertStringNotContainsString('user@example.com', $payload['message']);
            $this->assertStringNotContainsString('abc123', $payload['message']);
            $this->assertSame('[redacted]', $payload['context']['password']);
            $this->assertSame('[redacted]', $payload['context']['nested']['api_key']);
            $this->assertSame('[redacted]', $payload['context']['nested']['email']);
            $this->assertSame(500, $payload['context']['nested']['status']);

            return true;
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function monitoring_webhook_job_posts_signed_payload(): void
    {
        config([
            'monitoring.enabled' => true,
            'monitoring.webhook_url' => 'https://hooks.example.com/errors',
            'monitoring.webhook_secret' => 'test-secret',
        ]);
        Http::fake(['hooks.example.com/*' => Http::response('', 204)]);

        (new SendMonitoringWebhookJob([
            'event' => 'server_error',
            'fingerprint' => 'abc',
            'message' => 'boom',
        ]))->handle();

        Http::assertSent(function ($request) {
            $this->assertSame('https://hooks.example.com/errors', $request->url());
            $timestamp = $request->header('X-Monitoring-Timestamp')[0] ?? null;
            $signature = $request->header('X-Monitoring-Signature')[0] ?? null;
            $this->assertNotNull($timestamp);
            $expected = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.' . $request->body(),
                'test-secret',
            );
            $this->assertSame($expected, $signature);
            $this->assertSame('boom', json_decode($request->body(), true)['message']);

            return true;
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function monitoring_webhook_job_retries_on_5xx_and_drops_4xx(): void
    {
        config([
            'monitoring.enabled' => true,
            'monitoring.webhook_url' => 'https://hooks.example.com/errors',
        ]);

        Http::fakeSequence('hooks.example.com/*')
            ->push('', 503)
            ->push('', 400);
        try {
            (new SendMonitoringWebhookJob(['event' => 'server_error']))->handle();
            $this->fail('5xx should throw for queue retry');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }

        (new SendMonitoringWebhookJob(['event' => 'server_error']))->handle();
        $this->addToAssertionCount(1); // no throw: dropped
    }

        #[\PHPUnit\Framework\Attributes\Test]
    public function exception_handler_forwards_only_5xx_to_monitoring(): void
    {
        config([
            'monitoring.enabled' => true,
            'monitoring.webhook_url' => 'https://hooks.example.com/errors',
        ]);
        Queue::fake();
        $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);

        // 4xx: client behaviour, not forwarded.
        $handler->report(new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('nope'));
        $handler->report(new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('nope'));
        Queue::assertNothingPushed();

        // Unexpected / 5xx: forwarded once (deduped).
        $handler->report(new \RuntimeException('kaboom'));
        $handler->report(new \Symfony\Component\HttpKernel\Exception\HttpException(503, 'down'));
        Queue::assertPushed(SendMonitoringWebhookJob::class, 2);
    }

#[\PHPUnit\Framework\Attributes\Test]
    public function client_errors_endpoint_is_404_until_enabled_then_204(): void
    {
        // Disabled by default.
        $this->postJson('/api/v1/client-errors', ['message' => 'TypeError: x'])
            ->assertNotFound();

        config(['monitoring.client_errors' => true]);
        Queue::fake();

        $this->postJson('/api/v1/client-errors', [
            'message' => 'TypeError: cannot read x of undefined',
            'source' => 'window.onerror',
            'stack' => 'at foo (https://school.example/app.js?token=secret123:1:2)',
            'path' => '/reset-password',
            'occurred_at' => now()->toIso8601String(),
        ])->assertNoContent();

        // Validation caps.
        $this->postJson('/api/v1/client-errors', ['message' => str_repeat('a', 1001)])
            ->assertUnprocessable();
        $this->postJson('/api/v1/client-errors', [])
            ->assertUnprocessable();

        // Webhook forwarding only when monitoring itself is configured.
        Queue::assertNothingPushed();
        config([
            'monitoring.enabled' => true,
            'monitoring.webhook_url' => 'https://hooks.example.com/errors',
        ]);
        $this->postJson('/api/v1/client-errors', [
            'message' => 'Another error',
            'url' => 'https://school.example/verify-email?token=secret123&email=a@b.com',
        ])->assertNoContent();

        Queue::assertPushed(SendMonitoringWebhookJob::class, 1);
        Queue::assertPushed(SendMonitoringWebhookJob::class, function ($job) {
            $payload = (function () {
                return $this->payload;
            })->call($job);
            $this->assertSame('client_error', $payload['event']);
            // Query string (token) stripped.
            $this->assertSame('https://school.example/verify-email', $payload['url']);

            return true;
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_reports_monitoring_booleans_without_secrets(): void
    {
        $health = $this->getJson('/api/v1/health')->assertOk();
        $health->assertJsonPath('monitoring.enabled', false);
        $health->assertJsonPath('monitoring.webhook_configured', false);
        $health->assertJsonPath('monitoring.client_errors_enabled', false);

        config([
            'monitoring.enabled' => true,
            'monitoring.webhook_url' => 'https://hooks.example.com/secret-path',
            'monitoring.webhook_secret' => 'super-secret-value',
            'monitoring.client_errors' => true,
        ]);
        $health = $this->getJson('/api/v1/health')->assertOk();
        $health->assertJsonPath('monitoring.enabled', true);
        $health->assertJsonPath('monitoring.webhook_configured', true);
        $health->assertJsonPath('monitoring.client_errors_enabled', true);
        $this->assertStringNotContainsString('secret-path', $health->getContent());
        $this->assertStringNotContainsString('super-secret-value', $health->getContent());
    }

    // ------------------------------------------------------------------
    // 5. admin:recover
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_recover_creates_super_admin_and_audits(): void
    {
        config(['auth.recovery_password' => 'Recovered-Pass-2026!']);

        $this->artisan('admin:recover', ['email' => 'Boss@Example.com', '--force' => true])
            ->assertExitCode(0);

        $user = User::where('email', 'boss@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('super_admin', $user->role);
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('Recovered-Pass-2026!', $user->password));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.recovered',
            'model_id' => $user->id,
        ]);

        // And the recovered account can actually log in.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'boss@example.com',
            'password' => 'Recovered-Pass-2026!',
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_recover_resets_existing_user_and_revokes_sessions_and_tokens(): void
    {
        $user = $this->makeUser('parent', ['status' => 'disabled', 'email_verified_at' => null]);
        $token = $this->tokenFor($user);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => hash('sha256', 'reset-token'),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
        ]);
        DB::table('email_verification_tokens')->insert([
            'email' => $user->email,
            'token' => hash('sha256', 'verify-token'),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
        ]);

        config(['auth.recovery_password' => 'Reset-Password-2026!']);
        $this->artisan('admin:recover', ['email' => $user->email])
            ->expectsConfirmation(
                "This will RESET the existing account {$user->email} (current role: parent) to super_admin, replace its password, and revoke all its sessions. Continue?",
                'yes',
            )
            ->assertExitCode(0);

        $user->refresh();
        $this->assertSame('super_admin', $user->role);
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('Reset-Password-2026!', $user->password));
        $this->assertDatabaseCount('sessions', 0);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('email_verification_tokens', 0);

        // Old token is dead.
        $this->withHeaders($this->headers($token))
            ->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_recover_refuses_missing_weak_password_and_abort(): void
    {
        // Missing password.
        config(['auth.recovery_password' => null]);
        putenv('ADMIN_RECOVERY_PASSWORD');
        $this->artisan('admin:recover', ['email' => 'a@example.com', '--force' => true])
            ->assertExitCode(1);
        $this->assertDatabaseMissing('users', ['email' => 'a@example.com']);

        // Weak passwords.
        foreach (['short', 'password123', 'admin12345'] as $weak) {
            config(['auth.recovery_password' => $weak]);
            $this->artisan('admin:recover', ['email' => 'a@example.com', '--force' => true])
                ->assertExitCode(1);
        }
        // Contains the email local part.
        config(['auth.recovery_password' => 'bossman-2026!!']);
        $this->artisan('admin:recover', ['email' => 'bossman@example.com', '--force' => true])
            ->assertExitCode(1);
        $this->assertDatabaseMissing('users', ['email' => 'bossman@example.com']);

        // Invalid email.
        config(['auth.recovery_password' => 'Strong-Password-2026!']);
        $this->artisan('admin:recover', ['email' => 'not-an-email', '--force' => true])
            ->assertExitCode(1);

        // Confirmation declined: nothing created.
        $this->artisan('admin:recover', ['email' => 'newboss@example.com'])
            ->expectsConfirmation(
                'This will CREATE a new super_admin account for newboss@example.com. Continue?',
                'no',
            )
            ->assertExitCode(1);
        $this->assertDatabaseMissing('users', ['email' => 'newboss@example.com']);
    }

    // ------------------------------------------------------------------
    // 6. S3 storage switch config (no network)
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function storage_disks_default_to_local_and_switch_to_s3_by_env(): void
    {
        // Defaults in the test environment: local, unchanged roots.
        $this->assertSame('local', config('filesystems.disks.private.driver'));
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.private.root'));
        $this->assertSame('private', config('filesystems.disks.private.visibility'));
        $this->assertSame('local', config('filesystems.disks.public.driver'));
        $this->assertSame(storage_path('app/public'), config('filesystems.disks.public.root'));
        $this->assertSame('public', config('filesystems.disks.public.visibility'));

        $env = [
            'PRIVATE_DISK_DRIVER' => 's3',
            'PUBLIC_DISK_DRIVER' => 's3',
            'AWS_ACCESS_KEY_ID' => 'test-key',
            'AWS_SECRET_ACCESS_KEY' => 'test-secret',
            'AWS_DEFAULT_REGION' => 'eu-west-1',
            'AWS_BUCKET' => 'school-bucket',
            'AWS_URL' => 'https://cdn.example.com',
            'AWS_ENDPOINT' => 'https://s3.example.com',
        ];
        foreach ($env as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        try {
            $config = require config_path('filesystems.php');

            $private = $config['disks']['private'];
            $this->assertSame('s3', $private['driver']);
            $this->assertSame('private', $private['root']); // key prefix
            $this->assertSame('private', $private['visibility']);
            $this->assertSame('school-bucket', $private['bucket']);
            $this->assertSame('eu-west-1', $private['region']);
            $this->assertSame('https://s3.example.com', $private['endpoint']);

            $public = $config['disks']['public'];
            $this->assertSame('s3', $public['driver']);
            $this->assertSame('public', $public['root']);
            $this->assertSame('public', $public['visibility']);
            $this->assertSame('https://cdn.example.com/public', $public['url']);
            $this->assertSame('school-bucket', $public['bucket']);
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    }
}

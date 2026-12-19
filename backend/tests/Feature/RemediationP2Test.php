<?php

namespace Tests\Feature;

use App\Features\Payments\Services\RefundService;
use App\Jobs\RefreshStaleRefundsJob;
use App\Models\Payment;
use App\Models\Session;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the P2 (non-money-core) remediation bundle:
 *
 *  1. Refund sweep rotation: persistent failures in the oldest batch
 *     no longer starve newer refunds (job-level id cursor over
 *     RefundService::refresh()). The payment sweep cannot rotate
 *     without a PaymentService cursor/refreshOne — see
 *     RefreshStalePaymentsJob's class doc; not tested here because
 *     there is no behaviour change to pin beyond the warning log.
 *  2. Deleted-teacher rehire with the same email.
 *  3. Health probes the limiter store; /up is the same deep check.
 *  4. Forgot/resend/register share ONE per-email mail bucket;
 *     register has a per-email limiter across rotating IPs.
 *
 * No real gateway/mail traffic: the refund service is mocked, mail
 * endpoints use unknown/victim addresses with the array mailer.
 */
class RemediationP2Test extends TestCase
{
    // ------------------------------------------------------------------
    // 1. Refund sweep rotation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_sweep_rotates_past_persistently_failing_oldest_batch(): void
    {
        $ids = $this->seedStaleRefunds(7);

        $seen = [];
        $this->mock(RefundService::class, function ($mock) use (&$seen) {
            // Every refresh fails persistently (gateway down for
            // these, unconfirmable, ...): rotation must still move.
            $mock->shouldReceive('refresh')
                ->andReturnUsing(function ($admin, $refund) use (&$seen) {
                    $seen[] = $refund->id;
                    throw new \RuntimeException('gateway unreachable');
                });
        });

        // Batch of 3 over 7 stale refunds: 1-3, 4-6, 7, then wrap.
        // Before the fix every sweep re-took the oldest batch and
        // refunds 4-7 were never refreshed.
        foreach (range(1, 4) as $sweep) {
            (new RefreshStaleRefundsJob(batchSize: 3))->handle(app(RefundService::class));
        }

        $this->assertSame(
            [$ids[0], $ids[1], $ids[2], $ids[3], $ids[4], $ids[5], $ids[6], $ids[0], $ids[1], $ids[2]],
            $seen,
        );
        $this->assertSame($ids[2], (int) Cache::get(RefreshStaleRefundsJob::CURSOR_KEY));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_sweep_skips_gateways_without_a_configured_secret(): void
    {
        config(['services.flutterwave.secret_key' => null]);
        $ids = $this->seedStaleRefunds(1, 'flutterwave');
        $ids = array_merge($ids, $this->seedStaleRefunds(1, 'paystack'));

        $seen = [];
        $this->mock(RefundService::class, function ($mock) use (&$seen) {
            $mock->shouldReceive('refresh')
                ->andReturnUsing(function ($admin, $refund) use (&$seen) {
                    $seen[] = $refund->id;

                    return ['refund' => $refund, 'gateway_error' => null];
                });
        });

        (new RefreshStaleRefundsJob(batchSize: 50))->handle(app(RefundService::class));

        // The unconfigured-gateway refund does not consume a slot.
        $this->assertSame([$ids[1]], $seen);
    }

    // ------------------------------------------------------------------
    // 2. Deleted-teacher rehire
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function deleted_teacher_can_be_rehired_with_same_email(): void
    {
        [$headers, $teacherId, $user] = $this->makeTeacher('rehire@example.com');

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/teachers/{$teacherId}")
            ->assertOk();
        $this->assertSame('disabled', $user->fresh()->status);

        // Same email (different case), new password: rehire, not 422.
        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Rehired Teacher',
            'email' => 'Rehire@Example.com',
            'password' => 'new-teacher-password-2',
        ])->assertCreated()
            ->assertJsonPath('data.user_status', 'active');

        // Same user row relinked, exactly one user and one profile.
        $this->assertSame($user->id, User::where('email', 'rehire@example.com')->value('id'));
        $this->assertSame(1, User::where('email', 'rehire@example.com')->count());
        $this->assertSame(1, Teacher::where('user_id', $user->id)->count());
        $this->assertNotSame($teacherId, $created->json('data.id'));
        $this->assertSame('active', $user->fresh()->status);

        // New password works; the pre-delete password does not.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'rehire@example.com',
            'password' => 'new-teacher-password-2',
        ])->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'email' => 'rehire@example.com',
            'password' => 'teacher-password-1',
        ])->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'teacher.rehired',
            'model_type' => Teacher::class,
            'model_id' => $created->json('data.id'),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function rehire_without_password_rotates_credentials_and_revokes_sessions(): void
    {
        [$headers, $teacherId, $user] = $this->makeTeacher('rehire2@example.com');
        $oldToken = $this->createToken($user);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/teachers/{$teacherId}")
            ->assertOk();

        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Rehired Teacher',
            'email' => 'rehire2@example.com',
            // No password: unusable random, reset flow required.
        ])->assertCreated()->assertJsonPath('data.user_status', 'active');

        // Old password and old session stay dead after rehire.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'rehire2@example.com',
            'password' => 'teacher-password-1',
        ])->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer ' . $oldToken)
            ->getJson('/api/v1/teacher/me')
            ->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function rehire_never_converts_or_duplicates_other_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Parent account with that email: 422, account untouched.
        $parent = User::factory()->create([
            'email' => 'parent@example.com',
            'role' => 'parent',
            'status' => 'active',
        ]);
        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Not A Teacher',
            'email' => 'parent@example.com',
            'password' => 'teacher-password-1',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame('parent', $parent->fresh()->role);
        $this->assertSame(0, Teacher::where('user_id', $parent->id)->count());

        // Teacher who still has a profile: 422, no duplicate profile.
        [, , $teacherUser] = $this->makeTeacher('still@example.com', $headers);
        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Duplicate',
            'email' => 'still@example.com',
            'password' => 'teacher-password-1',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame(1, Teacher::where('user_id', $teacherUser->id)->count());

        // Non-admins cannot use the rehire path at all (route guard).
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($parent))
            ->postJson('/api/v1/admin/teachers', [
                'name' => 'Sneaky',
                'email' => 'sneaky@example.com',
            ])->assertForbidden();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function rehire_as_inactive_keeps_account_disabled(): void
    {
        [$headers, $teacherId, $user] = $this->makeTeacher('rehire3@example.com');
        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/teachers/{$teacherId}")
            ->assertOk();

        $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Rehired Inactive',
            'email' => 'rehire3@example.com',
            'password' => 'new-teacher-password-2',
            'status' => 'inactive',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.user_status', 'disabled');
        $this->assertSame('disabled', $user->fresh()->status);
    }

    // ------------------------------------------------------------------
    // 3. Health: limiter store + /up
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_and_up_are_the_same_deep_check(): void
    {
        foreach (['/api/v1/health', '/up'] as $path) {
            $this->getJson($path)
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('status', 'ok')
                ->assertJsonPath('checks.database', 'ok')
                ->assertJsonPath('checks.limiter', 'ok')
                ->assertJsonPath('checks.storage', 'ok');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_when_limiter_store_is_broken_but_everything_else_is_fine(): void
    {
        // CACHE_LIMITER_STORE=database with the cache table missing:
        // DB select-1, Redis and storage all pass, but every
        // throttled auth route would 500. Previously health said 200.
        config([
            'cache.limiter' => 'broken-limiter',
            'cache.stores.broken-limiter' => [
                'driver' => 'database',
                'table' => 'missing_cache_table_xyz',
                'connection' => null,
                'lock_connection' => null,
            ],
        ]);

        foreach (['/api/v1/health', '/up'] as $path) {
            $this->getJson($path)
                ->assertStatus(503)
                ->assertJsonPath('success', false)
                ->assertJsonPath('status', 'degraded')
                ->assertJsonPath('checks.database', 'ok')
                ->assertJsonPath('checks.limiter', 'unavailable')
                ->assertJsonPath('checks.storage', 'ok');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_when_limiter_store_name_is_invalid(): void
    {
        config(['cache.limiter' => 'no-such-store']);

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('checks.limiter', 'unavailable');
        $this->getJson('/up')->assertStatus(503);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_when_database_is_down_on_up_too(): void
    {
        DB::shouldReceive('select')
            ->andThrow(new \RuntimeException('connection refused'));

        $this->getJson('/up')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.database', 'unavailable');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_for_array_limiter_store_in_production(): void
    {
        // Array limiter in production = throttling does not persist
        // across requests; health must not call that ok.
        $this->app->detectEnvironment(fn () => 'production');
        config(['cache.limiter' => null, 'cache.default' => 'array']);

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('checks.limiter', 'unavailable');
    }

    // ------------------------------------------------------------------
    // 4. Shared mail bucket + register per-email limiter
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function forgot_and_resend_share_one_per_email_mail_bucket(): void
    {
        $statuses = [];
        // Rotating IPs + case variants: only the shared per-email
        // bucket can stop this. 3 forgot + 2 resend = 5 (the cap);
        // previously each endpoint granted its own 5 (10 total).
        foreach (range(1, 3) as $i) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/v1/auth/password/forgot', [
                    'email' => 'Victim@Example.com',
                ])->status();
        }
        foreach (range(4, 5) as $i) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/v1/auth/email/resend', [
                    'email' => 'victim@example.com',
                ])->status();
        }
        $statuses[] = $this
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])
            ->postJson('/api/v1/auth/email/resend', [
                'email' => 'victim@example.com',
            ])->status();
        $statuses[] = $this
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/v1/auth/password/forgot', [
                'email' => 'victim@example.com',
            ])->status();

        $this->assertSame([200, 200, 200, 200, 200, 429, 429], $statuses);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function register_draws_on_the_shared_mail_bucket(): void
    {
        // Register sends verification mail: 1 register + 4 forgot
        // reaches the shared 5/min per-email cap.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Victim',
                'email' => 'victim2@example.com',
                'password' => 'password1234',
                'password_confirmation' => 'password1234',
            ])->assertCreated();

        $statuses = [];
        foreach (range(2, 6) as $i) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/v1/auth/password/forgot', [
                    'email' => 'victim2@example.com',
                ])->status();
        }

        $this->assertSame([200, 200, 200, 200, 429], $statuses);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function register_per_email_limiter_cannot_be_reset_by_rotating_ips(): void
    {
        $statuses = [];
        foreach (range(1, 6) as $i) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$i}"])
                ->postJson('/api/v1/auth/register', [
                    'name' => 'Spray',
                    'email' => 'sprayed@example.com',
                    'password' => 'password1234',
                    'password_confirmation' => 'password1234',
                ])->status();
        }

        // First creates the account; repeats are 422 (taken) until
        // the per-email cap refuses the 6th outright, fresh IP or not.
        $this->assertSame([201, 422, 422, 422, 422, 429], $statuses);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return list<int> refund ids, oldest first */
    private function seedStaleRefunds(int $count, string $gateway = 'paystack'): array
    {
        $user = User::factory()->create(['role' => 'parent']);
        $payment = Payment::create([
            'user_id' => $user->id,
            'amount' => 1000,
            'currency' => 'NGN',
            'gateway' => $gateway,
            'gateway_reference' => 'REF-' . Str::random(12),
            'status' => 'successful',
        ]);

        $ids = [];
        foreach (range(1, $count) as $i) {
            $ids[] = DB::table('refunds')->insertGetId([
                'payment_id' => $payment->id,
                'requested_by' => $user->id,
                'amount' => 100,
                'currency' => 'NGN',
                'reason' => 'test',
                'status' => 'approved',
                'gateway' => $gateway,
                'created_at' => now()->subHours(2),
                'updated_at' => now()->subHours(1),
            ]);
        }

        return $ids;
    }

    /** @return array{0: array, 1: int, 2: User} admin headers, teacher id, linked user */
    private function makeTeacher(string $email, ?array $headers = null): array
    {
        if ($headers === null) {
            $admin = User::factory()->create(['role' => 'school_admin']);
            $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];
        }

        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/teachers', [
            'name' => 'Test Teacher',
            'email' => $email,
            'password' => 'teacher-password-1',
        ])->assertCreated();

        return [
            $headers,
            $created->json('data.id'),
            User::where('email', $email)->firstOrFail(),
        ];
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

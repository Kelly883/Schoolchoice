<?php

namespace Tests\Feature;

use App\Features\Payments\Services\PaymentService;
use App\Features\Payments\Services\RefundService;
use App\Jobs\RefreshStalePaymentsJob;
use App\Jobs\RefreshStaleRefundsJob;
use App\Models\Session;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the scheduler/health + auth-limiter +
 * teacher/user status-divergence + ops P2 fixes:
 *
 *  1. Stale payment/refund sweeps are queued jobs for the worker
 *     (which holds gateway secrets), never inline on the secret-less
 *     scheduler.
 *  2. Health is 200 only when DB+Redis+storage all pass; any failure
 *     is 503 degraded (never 500 from a Redis-backed throttle, never
 *     a degraded 200).
 *  3. Forgot-password / resend-verification have a per-email limiter
 *     that rotating source IPs cannot reset.
 *  4. Teacher/user status cannot silently undo each other (see
 *     User::booted / Teacher::booted).
 *  5. Queue retry_after exceeds the worker timeout.
 *
 * No real gateway/mail traffic: services are mocked, mail endpoints
 * are hit with unknown addresses (generic response, nothing sent).
 */
class SchedulerHealthFixTest extends TestCase
{
    // ------------------------------------------------------------------
    // 1. Scheduler sweep dispatch
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function scheduler_dispatches_refresh_sweeps_as_queued_jobs(): void
    {
        Queue::fake();

        $events = collect(app(Schedule::class)->events())
            ->keyBy(fn ($event) => $event->description);

        $this->assertArrayHasKey('refresh-stale-payments', $events);
        $this->assertArrayHasKey('refresh-stale-refunds', $events);

        // Running the scheduled events must only DISPATCH (the
        // scheduler has no gateway secrets); execution is the
        // worker's job.
        $events['refresh-stale-payments']->run($this->app);
        $events['refresh-stale-refunds']->run($this->app);

        Queue::assertPushedOn('default', RefreshStalePaymentsJob::class);
        Queue::assertPushedOn('default', RefreshStaleRefundsJob::class);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refresh_jobs_are_queued_with_sane_retries_and_timeout(): void
    {
        foreach ([new RefreshStalePaymentsJob, new RefreshStaleRefundsJob] as $job) {
            $this->assertInstanceOf(ShouldQueue::class, $job);
            $this->assertSame(3, $job->tries);
            $this->assertNotEmpty($job->backoff);
            // Job timeout < worker --timeout (180) < retry_after.
            $this->assertLessThan(180, $job->timeout);
            $this->assertLessThan(
                config('queue.connections.redis.retry_after'),
                $job->timeout
            );
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refresh_jobs_call_the_existing_service_sweeps(): void
    {
        $this->mock(PaymentService::class, function ($mock) {
            $mock->shouldReceive('refreshStalePending')->once()->andReturn(2);
        });
        // Refunds rotate at job level over the service's per-refund
        // refresh() (sweep-starvation fix, RemediationP2Test); with
        // no stale refunds seeded it must call nothing — in
        // particular not the oldest-first refreshStale() sweep.
        $this->mock(RefundService::class, function ($mock) {
            $mock->shouldNotReceive('refreshStale');
            $mock->shouldNotReceive('refresh');
        });

        // QUEUE_CONNECTION=sync in tests: dispatch processes the job
        // through the container exactly as the worker would.
        RefreshStalePaymentsJob::dispatch();
        RefreshStaleRefundsJob::dispatch();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function queue_retry_after_exceeds_worker_timeout(): void
    {
        // Worker --timeout=180 in docker-compose.yml and render.yaml.
        $this->assertGreaterThan(180, config('queue.connections.redis.retry_after'));
        $this->assertGreaterThan(180, config('queue.connections.database.retry_after'));
    }

    // ------------------------------------------------------------------
    // 2. Health
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_200_ok_when_all_checks_pass(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.redis', 'not_configured')
            ->assertJsonPath('checks.storage', 'ok');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_degraded_not_500_when_redis_and_limiter_are_down(): void
    {
        // Production shape during a Redis outage: cache + limiter on
        // Redis, Redis unreachable. Previously throttle:health 500'd
        // before the closure ran (and a reached closure returned a
        // degraded 200 hiding the outage from health checks).
        config([
            'cache.default' => 'redis',
            'cache.limiter' => 'redis',
            'queue.default' => 'redis',
            'database.redis.default.host' => '127.0.0.1',
            'database.redis.default.port' => 6399,
            'database.redis.cache.host' => '127.0.0.1',
            'database.redis.cache.port' => 6399,
        ]);

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('database', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.redis', 'unavailable')
            ->assertJsonPath('checks.storage', 'ok');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_degraded_when_database_is_down(): void
    {
        DB::shouldReceive('select')
            ->andThrow(new \RuntimeException('connection refused'));

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('database', 'unavailable')
            ->assertJsonPath('checks.database', 'unavailable');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_is_503_degraded_when_storage_is_unavailable(): void
    {
        // Private-disk root under a regular file: cannot be created
        // or written, whatever the process umask/permissions.
        config([
            'filesystems.disks.private.root' => __FILE__ . '/private',
        ]);

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.storage', 'unavailable');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_route_has_no_throttle_middleware(): void
    {
        $route = collect(Route::getRoutes())->first(
            fn ($r) => $r->getName() === 'health'
        );
        $this->assertNotNull($route);
        foreach ($route->gatherMiddleware() as $middleware) {
            $this->assertStringStartsNotWith('throttle', (string) $middleware);
        }
    }

    // ------------------------------------------------------------------
    // 3. Per-email limiter on mail-sending auth endpoints
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function forgot_password_per_email_limiter_cannot_be_reset_by_rotating_ips(): void
    {
        $statuses = [];
        for ($i = 1; $i <= 7; $i++) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/v1/auth/password/forgot', [
                    'email' => 'victim@example.com',
                ])->status();
        }

        // 5/min per email across all IPs; the 6th is refused even
        // though every request came from a fresh address.
        $this->assertSame([200, 200, 200, 200, 200, 429, 429], $statuses);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function resend_verification_per_email_limiter_cannot_be_reset_by_rotating_ips(): void
    {
        $statuses = [];
        for ($i = 1; $i <= 7; $i++) {
            $statuses[] = $this
                ->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/v1/auth/email/resend', [
                    'email' => 'Victim@Example.com ', // case/space-insensitive key
                ])->status();
        }

        $this->assertSame([200, 200, 200, 200, 200, 429, 429], $statuses);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function single_legitimate_forgot_and_resend_requests_are_unaffected(): void
    {
        $this->postJson('/api/v1/auth/password/forgot', [
            'email' => 'someone@example.com',
        ])->assertOk();

        $this->postJson('/api/v1/auth/email/resend', [
            'email' => 'someone@example.com',
        ])->assertOk();
    }

    // ------------------------------------------------------------------
    // 4. Teacher/user status single source of truth
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_disable_forces_teacher_inactive_and_teacher_reactivation_does_not_reenable_user(): void
    {
        [$adminHeaders, $teacherId, $user] = $this->makeTeacher('held.teacher@example.com');
        $portalToken = $this->createToken($user);

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/disable")
            ->assertOk()
            ->assertJsonPath('data.status', 'disabled')
            ->assertJsonPath('data.teacher_status', 'inactive');
        $this->assertSame('inactive', Teacher::find($teacherId)->status);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);

        // Flipping the teacher record back to active must NOT undo
        // the admin disablement.
        $this->withHeaders($adminHeaders)
            ->putJson("/api/v1/admin/teachers/{$teacherId}", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.user_status', 'disabled');

        $this->assertSame('disabled', $user->fresh()->status);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'held.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_DISABLED');
        $this->withHeader('Authorization', 'Bearer ' . $portalToken)
            ->getJson('/api/v1/teacher/me')
            ->assertStatus(401);

        // Admin user-enable is the only re-enable path.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/enable")
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.teacher_status', 'active');
        $this->postJson('/api/v1/auth/login', [
            'email' => 'held.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_inactive_then_active_stays_disabled_until_admin_enables_user(): void
    {
        [$adminHeaders, $teacherId, $user] = $this->makeTeacher('cycle.teacher@example.com');

        $this->withHeaders($adminHeaders)
            ->putJson("/api/v1/admin/teachers/{$teacherId}", ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.user_status', 'disabled');
        $this->assertSame('disabled', $user->fresh()->status);

        $this->withHeaders($adminHeaders)
            ->putJson("/api/v1/admin/teachers/{$teacherId}", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.user_status', 'disabled');
        $this->postJson('/api/v1/auth/login', [
            'email' => 'cycle.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertForbidden();

        // Admin enable restores both records.
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/enable")
            ->assertOk()
            ->assertJsonPath('data.teacher_status', 'active');
        $this->assertSame('active', $user->fresh()->status);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'cycle.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_enable_restores_inactive_teacher_and_disable_overrides_on_leave(): void
    {
        [$adminHeaders, $teacherId, $user] = $this->makeTeacher('leave.teacher@example.com');

        // on_leave keeps account access.
        $this->withHeaders($adminHeaders)
            ->putJson("/api/v1/admin/teachers/{$teacherId}", ['status' => 'on_leave'])
            ->assertOk()
            ->assertJsonPath('data.user_status', 'active');
        $this->postJson('/api/v1/auth/login', [
            'email' => 'leave.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertOk();

        // Admin disable overrides on_leave -> inactive; enable
        // restores active (on_leave is not remembered).
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/disable")
            ->assertOk()
            ->assertJsonPath('data.teacher_status', 'inactive');
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/admin/users/{$user->id}/enable")
            ->assertOk()
            ->assertJsonPath('data.teacher_status', 'active');
        $this->assertSame('active', Teacher::find($teacherId)->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_destroy_disables_linked_user_and_revokes_sessions(): void
    {
        [$adminHeaders, $teacherId, $user] = $this->makeTeacher('gone.teacher@example.com');
        $token = $this->createToken($user);

        $this->withHeaders($adminHeaders)
            ->deleteJson("/api/v1/admin/teachers/{$teacherId}")
            ->assertOk();

        $this->assertDatabaseMissing('teachers', ['id' => $teacherId]);
        // User row kept for audit/history, but disabled.
        $this->assertSame('disabled', $user->fresh()->status);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/me')
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'gone.teacher@example.com',
            'password' => 'teacher-password-1',
        ])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_DISABLED');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array{0: array, 1: int, 2: User} admin headers, teacher id, linked user */
    private function makeTeacher(string $email): array
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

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

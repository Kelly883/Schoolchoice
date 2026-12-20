<?php

use App\Jobs\RefreshStalePaymentsJob;
use App\Jobs\RefreshStaleRefundsJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes / Scheduler
|--------------------------------------------------------------------------
| Requires `php artisan schedule:run` every minute (cron) or
| `php artisan schedule:work` as a long-running process in production.
|
| Secret minimisation: the scheduler service is deployed WITHOUT mail,
| gateway or admin-seed secrets (docker-compose.yml / render.yaml).
| Anything needing those credentials must be dispatched as a queued
| job for the worker, never executed inline here — an inline gateway
| call from the scheduler silently no-ops (services skip gateways
| with no configured secret), which is exactly the failure this
| dispatch shape prevents.
*/

// Prune expired bearer sessions and stale auth tokens.
Schedule::call(function () {
    DB::table('sessions')->where('expires_at', '<', now())->delete();
    DB::table('email_verification_tokens')->where('expires_at', '<', now())->delete();
    DB::table('password_reset_tokens')->where('expires_at', '<', now())->delete();
})->hourly()->name('prune-expired-sessions-and-tokens')->withoutOverlapping();

// Audit-log retention (AUDIT_LOG_RETENTION_DAYS, default 365; 0 = keep forever).
Schedule::call(function () {
    $days = (int) env('AUDIT_LOG_RETENTION_DAYS', 365);
    if ($days > 0) {
        DB::table('audit_logs')->where('created_at', '<', now()->subDays($days))->delete();
    }
})->daily()->name('prune-audit-logs')->withoutOverlapping();

// Reconcile stale pending payments / in-flight refunds against the
// gateways (missed webhooks). DISPATCHED to the default queue: the
// worker holds the gateway secrets, the scheduler does not. Separate
// jobs so one sweep failing/retrying never blocks the other.
Schedule::job(new RefreshStalePaymentsJob)
    ->everyThirtyMinutes()
    ->name('refresh-stale-payments')
    ->withoutOverlapping();

Schedule::job(new RefreshStaleRefundsJob)
    ->everyThirtyMinutes()
    ->name('refresh-stale-refunds')
    ->withoutOverlapping();

// Scheduler heartbeat for GET /api/v1/health (operations.scheduler):
// proof the scheduler process is alive and ticking. Written to the
// shared cache store (redis in production); health reports it stale
// after 3 minutes. Payload-only signal — never flips health status.
Schedule::call(function () {
    Cache::put('scheduler:heartbeat', now()->toIso8601String(), now()->addMinutes(10));
})->everyMinute()->name('scheduler-heartbeat')->withoutOverlapping();

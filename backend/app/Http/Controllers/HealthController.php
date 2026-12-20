<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Deep health for GET /api/v1/health and GET /up (both routes point
 * here so they can never disagree: /up previously was Laravel's bare
 * liveness view and returned 200 through DB/Redis outages).
 *
 * Checks: database, Redis (when any subsystem is configured to use
 * it), the rate-limiter store, and storage writability. ANY failed
 * check is `degraded` with HTTP 503, so load balancers / platform
 * health checks stop routing to / restart a node whose
 * queue/cache/session/limiter store or disk is dead. Nothing here
 * may throw a 500.
 *
 * The limiter store is probed explicitly (round-trip write/read/
 * delete on the exact store RateLimiter uses): it can be broken
 * while every other check passes — e.g. CACHE_LIMITER_STORE=database
 * with the cache table missing, or a mistyped store name — in which
 * case auth/public routes 500 in throttle middleware while a
 * DB/Redis/storage-only health check still reported 200.
 *
 * Deliberately NO `throttle:*` middleware on either route: the
 * limiter store is Redis in production (or the database with
 * CACHE_LIMITER_STORE=database), so throttle middleware 500s before
 * this controller runs precisely when Redis/DB is down — the moment
 * health must answer 503. Instead a fail-open in-controller limiter
 * caps abuse when the limiter store works; when it does not, the
 * limiter probe below reports the outage as 503 degraded.
 */
class HealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $key = 'health:' . $request->ip();
            $tooMany = $this->withSavepoint(
                fn () => RateLimiter::tooManyAttempts($key, 60),
            );
            if ($tooMany) {
                return response()->json([
                    'success' => false,
                    'status' => 'degraded',
                    'message' => 'Too many health checks.',
                    'code' => 'TOO_MANY_REQUESTS',
                ], 429);
            }
            $this->withSavepoint(fn () => RateLimiter::hit($key, 60));
        } catch (\Throwable) {
            // Limiter store unavailable: fail open here; the probe
            // below reports it as a failed check (503), it is no
            // longer silently swallowed into a healthy 200.
        }

        try {
            DB::select('select 1');
            $database = 'ok';
        } catch (\Throwable) {
            $database = 'unavailable';
        }

        $redisConfigured = config('cache.default') === 'redis'
            || config('queue.default') === 'redis'
            || config('session.driver') === 'redis'
            || config('cache.limiter') === 'redis';
        if (!$redisConfigured) {
            $redis = 'not_configured';
        } else {
            try {
                $pong = Redis::connection()->ping();
                $redis = ($pong === true || strtoupper((string) $pong) === 'PONG' || (is_object($pong) && strtoupper((string) $pong) === 'PONG'))
                    ? 'ok'
                    : 'unavailable';
            } catch (\Throwable) {
                $redis = 'unavailable';
            }
        }

        $limiter = $this->probeLimiterStore();

        // Writable-directory check that tolerates a not-yet-created leaf
        // (e.g. storage/app/private before the first upload / entrypoint
        // mkdir) when its nearest existing ancestor is a writable
        // directory, but fails when a path component exists as a
        // non-directory or the ancestor is not writable.
        $writableDir = function (?string $path): bool {
            if (!is_string($path) || $path === '') {
                return false;
            }
            $candidate = $path;
            while (!file_exists($candidate)) {
                $parent = dirname($candidate);
                if ($parent === $candidate) {
                    return false;
                }
                $candidate = $parent;
            }

            return is_dir($candidate) && is_writable($candidate);
        };

        $privateRoot = config('filesystems.disks.private.driver') === 'local'
            ? config('filesystems.disks.private.root')
            : null;
        $storage = $writableDir(storage_path())
            && $writableDir(storage_path('framework'))
            && $writableDir(storage_path('logs'))
            && ($privateRoot === null || $writableDir($privateRoot))
            ? 'ok'
            : 'unavailable';

        $healthy = $database === 'ok'
            && $redis !== 'unavailable'
            && $limiter === 'ok'
            && $storage === 'ok';

        // Operational depth (payload only): queue depth / failed
        // jobs / scheduler heartbeat / disk headroom NEVER flip the
        // HTTP status by themselves — a deep queue is a worker
        // scaling signal, not a reason for the load balancer to stop
        // routing to a node that is otherwise serving. Thresholds:
        // queue degraded > 1000 pending, failed_jobs degraded > 0 in
        // the last 24h (reported as total + recent), scheduler stale
        // when the heartbeat is older than 3 minutes, disk degraded
        // below 10% free, critical below 5% free.
        $operations = $this->operations();

        return response()->json([
            'success' => $healthy,
            'status' => $healthy ? 'ok' : 'degraded',
            'database' => $database,
            'checks' => [
                'database' => $database,
                'redis' => $redis,
                'limiter' => $limiter,
                'storage' => $storage,
            ],
            // Monitoring configuration as booleans only — never the
            // webhook URL or secret. Does not affect health status:
            // monitoring off is a valid operator choice.
            'operations' => $operations,
            'monitoring' => [
                'enabled' => (bool) config('monitoring.enabled'),
                'webhook_configured' => is_string(config('monitoring.webhook_url'))
                    && trim((string) config('monitoring.webhook_url')) !== '',
                'client_errors_enabled' => (bool) config('monitoring.client_errors'),
            ],
            'version' => (string) config('app.version', 'dev'),
            'timestamp' => now()->toIso8601String(),
        ], $healthy ? 200 : 503);
    }

    /**
     * Queue depth, failed jobs, scheduler heartbeat and disk free %.
     * Every probe is failure-isolated: an unavailable table/store
     * reports null/'unknown' instead of throwing.
     */
    private function operations(): array
    {
        $queueConnection = (string) config('queue.default');
        $queueDepth = null;
        $queueStatus = 'unknown';
        try {
            $queueDepth = match (config("queue.connections.{$queueConnection}.driver")) {
                'database' => (int) DB::table(config("queue.connections.{$queueConnection}.table", 'jobs'))->count(),
                'redis' => (int) Redis::connection(config("queue.connections.{$queueConnection}.connection", 'default'))
                    ->llen('queues:' . config("queue.connections.{$queueConnection}.queue", 'default')),
                'sync' => 0,
                default => null,
            };
            $queueStatus = $queueDepth === null ? 'unknown'
                : ($queueDepth > 1000 ? 'degraded' : 'ok');
        } catch (\Throwable) {
            $queueDepth = null;
            $queueStatus = 'unknown';
        }

        $failedJobs = null;
        $failedJobs24h = null;
        try {
            $failedTable = config('queue.failed.table', 'failed_jobs');
            $failedJobs = (int) DB::table($failedTable)->count();
            $failedJobs24h = (int) DB::table($failedTable)
                ->where('failed_at', '>=', now()->subDay())
                ->count();
        } catch (\Throwable) {
        }

        $heartbeatAt = null;
        $heartbeatAge = null;
        $schedulerStatus = 'unknown';
        try {
            $raw = Cache::get('scheduler:heartbeat');
            if (is_string($raw) && $raw !== '') {
                $heartbeatAt = \Illuminate\Support\Carbon::parse($raw);
                $heartbeatAge = max(0, now()->timestamp - $heartbeatAt->timestamp);
                $schedulerStatus = $heartbeatAge <= 180 ? 'ok' : 'stale';
            }
        } catch (\Throwable) {
        }

        $diskFreePercent = null;
        $diskStatus = 'unknown';
        try {
            $total = @disk_total_space(storage_path());
            $free = @disk_free_space(storage_path());
            if ($total && $free !== false && $total > 0) {
                $diskFreePercent = round(($free / $total) * 100, 1);
                $diskStatus = $diskFreePercent < 5 ? 'critical'
                    : ($diskFreePercent < 10 ? 'degraded' : 'ok');
            }
        } catch (\Throwable) {
        }

        return [
            'queue' => [
                'connection' => $queueConnection,
                'depth' => $queueDepth,
                'status' => $queueStatus,
                'degraded_threshold' => 1000,
            ],
            'failed_jobs' => [
                'total' => $failedJobs,
                'last_24h' => $failedJobs24h,
                'status' => $failedJobs24h === null ? 'unknown'
                    : ($failedJobs24h > 0 ? 'degraded' : 'ok'),
            ],
            'scheduler' => [
                'heartbeat_at' => $heartbeatAt?->toIso8601String(),
                'heartbeat_age_seconds' => $heartbeatAge,
                'status' => $schedulerStatus,
                'stale_after_seconds' => 180,
            ],
            'disk' => [
                'free_percent' => $diskFreePercent,
                'status' => $diskStatus,
                'degraded_below_percent' => 10,
                'critical_below_percent' => 5,
            ],
        ];
    }

    /**
     * Round-trip the exact cache store the rate limiter uses
     * (config cache.limiter, falling back to the default store —
     * the same resolution Illuminate\Cache\RateLimiter performs).
     * A store that cannot write/read back is 'unavailable': every
     * throttled route would 500, so the node is not healthy.
     *
     * In production an array/null limiter store is also
     * 'unavailable': limits would not be shared or even persist
     * across php-fpm requests, i.e. throttling silently does not
     * exist. Outside production (tests/local single process) it is
     * a legitimate store and is probed normally.
     */
    private function probeLimiterStore(): string
    {
        $storeName = config('cache.limiter') ?: config('cache.default');
        $driver = is_string($storeName)
            ? config("cache.stores.{$storeName}.driver")
            : null;

        if (app()->environment('production')
            && in_array($driver, ['array', 'null'], true)) {
            return 'unavailable';
        }

        try {
            $store = Cache::store($storeName);
            $probeKey = 'health:limiter-probe:' . Str::random(16);
            $roundTripped = $this->withSavepoint(function () use ($store, $probeKey) {
                $store->put($probeKey, 'ok', 10);
                $ok = $store->get($probeKey) === 'ok';
                $store->forget($probeKey);

                return $ok;
            });

            return $roundTripped ? 'ok' : 'unavailable';
        } catch (\Throwable) {
            return 'unavailable';
        }
    }

    /**
     * Run a probe inside a savepoint when a transaction is already
     * open: on PostgreSQL a failed query (e.g. probing a missing
     * cache table) otherwise aborts the whole transaction and every
     * later check reports unavailable. The savepoint rollback
     * restores the transaction; probe writes never persist.
     */
    private function withSavepoint(callable $probe): mixed
    {
        if (DB::transactionLevel() === 0) {
            return $probe();
        }
        DB::beginTransaction();
        try {
            $result = $probe();
            DB::rollBack();

            return $result;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }
}

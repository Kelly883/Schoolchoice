<?php

use Illuminate\Support\Str;

return [
    'default' => env('CACHE_STORE', 'file'),
    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'database' => [
            'driver' => 'database',
            'table' => 'cache',
            'connection' => null,
            'lock_connection' => null,
        ],
        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],
        // Production store (CACHE_STORE=redis). Rate limiting uses the
        // cache store, so this must be shared across instances; the
        // connection is the 'cache' Redis connection in
        // config/database.php (REDIS_URL / REDIS_HOST). Requires the
        // phpredis extension (installed in backend/Dockerfile).
        'redis' => [
            'driver' => 'redis',
            'connection' => 'cache',
            'lock_connection' => 'default',
        ],
    ],
    // Rate-limiter store. Defaults to the cache store. Production
    // sets CACHE_LIMITER_STORE=database (shared, non-Redis) so
    // throttling survives a Redis outage; file would make limits
    // per-instance and array/null would not persist across requests
    // at all. HealthController probes this exact store and reports
    // 503 degraded when it is broken (or array/null in production).
    'limiter' => env('CACHE_LIMITER_STORE'),

    'prefix' => env('CACHE_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_') . '_cache'),
];

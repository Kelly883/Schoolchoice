<?php

return [
    // Queued mail (verification / password reset) and the scheduled
    // payment/refund refresh jobs run through this connection.
    // Production: redis (shared, persistent) with a worker process;
    // database is the no-Redis fallback and needs the jobs +
    // failed_jobs tables (both migrated).
    //
    // retry_after MUST exceed the worker --timeout (180s in
    // docker-compose.yml / render.yaml; longest job $timeout is
    // 170s, app/Jobs/RefreshStale*Job). If retry_after <= timeout, a
    // job still running at retry_after is redelivered to another
    // worker and runs concurrently with itself. 240 = 180 + 60s
    // margin. Keep all three numbers in sync when changing any.
    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 240),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 240),
            'block_for' => null,
            'after_commit' => false,
        ],
    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],
];

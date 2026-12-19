<?php

use Illuminate\Support\Str;

return [
    // Laravel reads 'driver' here (the old 'default' key was ignored,
    // silently falling back to the framework default).
    'driver' => env('SESSION_DRIVER', 'file'),
    'lifetime' => env('SESSION_LIFETIME', 120),
    'expire_on_close' => false,
    'encrypt' => env('SESSION_ENCRYPT', false),
    'files' => storage_path('framework/sessions'),
    'connection' => env('SESSION_CONNECTION'),
    // Deliberately NOT 'sessions': that table belongs to the API bearer
    // sessions (App\Models\Session). Pointing Laravel's database session
    // driver at it would corrupt bearer auth, so the table name is
    // distinct and SESSION_DRIVER=database is rejected at boot
    // (AppServiceProvider) unless this table is created on purpose.
    'table' => env('SESSION_TABLE', 'laravel_sessions'),
    'store' => env('SESSION_STORE'),
    'lottery' => [2, 100],
    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug(env('APP_NAME', 'laravel'), '_') . '_session'
    ),
    'path' => env('SESSION_PATH', '/'),
    'domain' => env('SESSION_DOMAIN'),
    'secure' => env('SESSION_SECURE_COOKIE'),
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,

    // API bearer-session timeouts (minutes), enforced by BearerTokenAuth.
    'idle_timeout_minutes' => (int) env('SESSION_IDLE_TIMEOUT_MINUTES', 30),
    'absolute_timeout_minutes' => (int) env('SESSION_ABSOLUTE_TIMEOUT_MINUTES', 480),
];

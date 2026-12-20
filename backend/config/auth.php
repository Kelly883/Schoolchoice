<?php

return [
    'defaults' => [
        'guard' => 'web',
        'passwords' => 'users',
    ],

    /*
    | API authentication uses the custom BearerTokenAuth middleware
    | (alias `bearer`, backed by the `sessions` table), not a Laravel
    | guard driver. The `api` guard below is only a fallback so that
    | Auth::guard('api') / $request->user('api') never resolve an
    | undefined driver.
    */
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'api' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => App\Models\User::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => 10800,

    /*
    | Break-glass admin recovery (`php artisan admin:recover {email}`).
    | The new super-admin password is read ONLY from this env var —
    | never from a CLI argument (shell history / process list). Set
    | it, run the command, then REMOVE it from the environment.
    | Read through config so it works with config:cache (the env var
    | must be set before `php artisan config:cache`, or the cache
    | cleared for the recovery run).
    */
    'recovery_password' => env('ADMIN_RECOVERY_PASSWORD'),
];

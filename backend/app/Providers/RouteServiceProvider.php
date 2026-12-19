<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;

class RouteServiceProvider extends ServiceProvider
{
    public const HOME = '/';

    public function boot(): void
    {
        $this->routes(function () {
            // /up is deep health, identical to /api/v1/health (same
            // controller) — NOT Laravel's bare liveness view, which
            // returned 200 through DB/Redis outages. Registered
            // outside the web/api groups on purpose: web session
            // middleware (SESSION_DRIVER=redis in production) would
            // 500 before the controller during a Redis outage, and
            // throttle middleware would do the same when the limiter
            // store is down. Health must answer 503 degraded itself.
            Route::get('up', \App\Http\Controllers\HealthController::class)
                ->name('up');

            Route::middleware('api')
                ->prefix('api/v1')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}

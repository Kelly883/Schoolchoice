<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| Loaded by RouteServiceProvider with the 'api' middleware group under
| the /api/v1 prefix. Feature route files live under app/Features.
*/

// Deep health (DB + Redis + limiter store + storage); /up points at
// the same controller (RouteServiceProvider) so the two can never
// disagree. No throttle middleware — see HealthController.
Route::get('health', \App\Http\Controllers\HealthController::class)->name('health');

$featureRoutes = glob(base_path('app/Features/*/Routes/*.php')) ?: [];
sort($featureRoutes);

foreach ($featureRoutes as $routeFile) {
    require $routeFile;
}

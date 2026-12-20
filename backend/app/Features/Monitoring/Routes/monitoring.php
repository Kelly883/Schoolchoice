<?php

use Illuminate\Support\Facades\Route;
use App\Features\Monitoring\Controllers\ClientErrorController;

// Browser error reports: no auth, throttled, config-gated in the
// controller (404 unless MONITORING_CLIENT_ERRORS=true).
Route::post('client-errors', [ClientErrorController::class, 'store'])
    ->middleware('throttle:client-errors');

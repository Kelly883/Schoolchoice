<?php

use Illuminate\Support\Facades\Route;
use App\Features\Settings\Controllers\DashboardController;
use App\Features\Settings\Controllers\SettingsController;

// Public school profile (name/contact) — consumed by the portal layouts.
Route::get('settings/school', [SettingsController::class, 'show'])
    ->middleware('public-cache');

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'admin']);
    Route::put('settings/school', [SettingsController::class, 'update']);
});

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'parent']);
});

<?php

use Illuminate\Support\Facades\Route;
use App\Features\Reports\Controllers\ReportController;

// Role-scoped reports: admissions officers see enrollment + the
// admissions funnel, finance officers see fees, attendance is
// full-admin only. CSV (?format=csv) follows the same guards.
Route::prefix('admin/reports')->group(function () {
    Route::middleware(['bearer', 'role:super_admin,school_admin,admissions_officer'])
        ->group(function () {
            Route::get('enrollment', [ReportController::class, 'enrollment']);
            Route::get('admissions', [ReportController::class, 'admissions']);
        });

    Route::middleware(['bearer', 'role:super_admin,school_admin,finance_officer'])
        ->group(function () {
            Route::get('fees', [ReportController::class, 'fees']);
        });

    Route::middleware(['bearer', 'role:super_admin,school_admin'])
        ->group(function () {
            Route::get('attendance', [ReportController::class, 'attendance']);
        });
});

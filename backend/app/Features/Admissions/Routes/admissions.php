<?php

use Illuminate\Support\Facades\Route;
use App\Features\Admissions\Controllers\ApplicationController;
use App\Features\Admissions\Controllers\TourController;

Route::prefix('admissions')->group(function () {
    // Public
    Route::post('applications', [ApplicationController::class, 'store'])
        ->middleware('throttle:public-submit');
    Route::get('applications/track', [ApplicationController::class, 'track'])
        ->middleware('throttle:application-track');
    Route::post('tours', [TourController::class, 'store'])
        ->middleware('throttle:public-submit');

    // Protected
    Route::middleware(['bearer', 'role:super_admin,school_admin,admissions_officer'])->group(function () {
        Route::get('applications', [ApplicationController::class, 'index']);
        Route::get('applications/{id}', [ApplicationController::class, 'show']);
        Route::patch('applications/{id}', [ApplicationController::class, 'update']);
        Route::post('applications/{id}/documents', [ApplicationController::class, 'uploadDocument']);
        Route::get('applications/{id}/documents', [ApplicationController::class, 'documents']);
        Route::patch('applications/{id}/status', [ApplicationController::class, 'updateStatus']);
        Route::get('tours/{id}', [TourController::class, 'show']);
        Route::patch('tours/{id}', [TourController::class, 'update']);
    });
});

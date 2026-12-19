<?php

use Illuminate\Support\Facades\Route;
use App\Features\Admissions\Controllers\ApplicationController;
use App\Features\Admissions\Controllers\ScheduleController;
use App\Features\Admissions\Controllers\TourController;

Route::prefix('admissions')->group(function () {
    // Public: submit, track, pay/verify the application fee and
    // download the admission letter — all authenticated by the
    // application number + tracking token and/or applicant email.
    Route::post('applications', [ApplicationController::class, 'store'])
        ->middleware('throttle:public-submit');
    Route::get('applications/track', [ApplicationController::class, 'track'])
        ->middleware('throttle:application-track');
    Route::post('applications/fee/pay', [ApplicationController::class, 'payFee'])
        ->middleware(['throttle:application-track', 'throttle:payment-initialize']);
    Route::post('applications/fee/verify', [ApplicationController::class, 'verifyFee'])
        ->middleware(['throttle:application-track', 'throttle:payment-verify']);
    Route::get('applications/letter', [ApplicationController::class, 'letterPublic'])
        ->middleware('throttle:application-track');
    Route::post('tours', [TourController::class, 'store'])
        ->middleware('throttle:public-submit');

    // Admin / admissions officers.
    Route::middleware(['bearer', 'role:super_admin,school_admin,admissions_officer'])->group(function () {
        Route::get('applications', [ApplicationController::class, 'index']);
        // Export must precede applications/{id}.
        Route::get('applications/export', [ApplicationController::class, 'export']);
        Route::get('applications/{id}', [ApplicationController::class, 'show'])->whereNumber('id');
        Route::patch('applications/{id}', [ApplicationController::class, 'update'])->whereNumber('id');
        Route::post('applications/{id}/documents', [ApplicationController::class, 'uploadDocument'])->whereNumber('id');
        Route::get('applications/{id}/documents', [ApplicationController::class, 'documents'])->whereNumber('id');
        Route::patch('applications/{id}/status', [ApplicationController::class, 'updateStatus'])->whereNumber('id');
        Route::get('applications/{id}/letter', [ApplicationController::class, 'letterAdmin'])->whereNumber('id');
        Route::post('applications/{id}/convert', [ApplicationController::class, 'convert'])->whereNumber('id');
        Route::post('applications/{id}/message', [ApplicationController::class, 'message'])->whereNumber('id');
        Route::get('applications/{id}/communications', [ApplicationController::class, 'communications'])->whereNumber('id');
        Route::post('applications/{id}/schedule', [ScheduleController::class, 'assign'])->whereNumber('id');

        Route::get('slots', [ScheduleController::class, 'indexSlots']);
        Route::post('slots', [ScheduleController::class, 'storeSlot']);
        Route::patch('slots/{id}', [ScheduleController::class, 'updateSlot'])->whereNumber('id');
        Route::patch('schedule-assignments/{id}', [ScheduleController::class, 'updateAssignment'])->whereNumber('id');

        Route::get('tours/{id}', [TourController::class, 'show']);
        Route::patch('tours/{id}', [TourController::class, 'update']);
    });
});

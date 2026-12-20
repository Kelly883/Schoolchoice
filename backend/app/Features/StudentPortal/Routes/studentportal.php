<?php

use Illuminate\Support\Facades\Route;
use App\Features\StudentPortal\Controllers\StudentPortalController;

/*
 * Student portal. Role gate is student-only; every endpoint derives
 * the student from students.user_id and only ever returns that
 * student's own data. No fees/payments endpoints by design.
 */
Route::prefix('student')->middleware(['bearer', 'role:student'])->group(function () {
    Route::get('me', [StudentPortalController::class, 'me']);
    Route::patch('profile', [StudentPortalController::class, 'updateProfile']);
    Route::post('password/change', [StudentPortalController::class, 'changePassword']);

    Route::get('dashboard', [StudentPortalController::class, 'dashboard']);
    Route::get('timetable', [StudentPortalController::class, 'timetable']);
    Route::get('attendance', [StudentPortalController::class, 'attendance']);
    Route::get('results', [StudentPortalController::class, 'results']);
    Route::get('report-card', [StudentPortalController::class, 'reportCard']);
    Route::get('announcements', [StudentPortalController::class, 'announcements']);
    Route::get('documents', [StudentPortalController::class, 'documents']);
    Route::get('documents/{id}/download', [StudentPortalController::class, 'documentDownload'])
        ->whereNumber('id');

    Route::get('assignments', [StudentPortalController::class, 'assignments']);
    Route::get('assignments/{id}', [StudentPortalController::class, 'assignmentShow'])->whereNumber('id');
    Route::post('assignments/{id}/submit', [StudentPortalController::class, 'submit'])->whereNumber('id')
        ->middleware('throttle:upload');
    Route::get('assignments/{id}/attachment', [StudentPortalController::class, 'assignmentAttachment'])
        ->whereNumber('id');
    Route::get('assignments/{id}/submission/file', [StudentPortalController::class, 'submissionFile'])
        ->whereNumber('id');
});

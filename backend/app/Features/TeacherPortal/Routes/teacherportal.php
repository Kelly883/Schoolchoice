<?php

use Illuminate\Support\Facades\Route;
use App\Features\TeacherPortal\Controllers\TeacherPortalController;

/*
 * Teacher portal. Role gate is teacher-only: admins, parents and
 * students are denied here, and teachers remain denied on /admin/*
 * and /parent/* by those features' own role middleware.
 *
 * Attendance roster/mark and the lean teacher/classes list already
 * exist in the Attendance feature (same prefix + middleware) and are
 * reused as-is; everything else for the portal lives here.
 */
Route::prefix('teacher')->middleware(['bearer', 'role:teacher'])->group(function () {
    Route::get('me', [TeacherPortalController::class, 'me']);
    Route::patch('profile', [TeacherPortalController::class, 'updateProfile']);
    Route::post('password/change', [TeacherPortalController::class, 'changePassword']);

    Route::get('dashboard', [TeacherPortalController::class, 'dashboard']);
    Route::get('my-classes', [TeacherPortalController::class, 'myClassesIndex']);
    Route::get('classes/{id}', [TeacherPortalController::class, 'classShow'])->whereNumber('id');
    Route::get('classes/{id}/students', [TeacherPortalController::class, 'classStudents'])->whereNumber('id');

    Route::get('attendance/summary', [TeacherPortalController::class, 'attendanceSummary']);

    Route::get('results/options', [TeacherPortalController::class, 'resultsOptions']);
    Route::get('results/grid', [TeacherPortalController::class, 'resultsGrid']);
    Route::post('results/bulk', [TeacherPortalController::class, 'resultsBulkStore']);

    Route::get('timetable', [TeacherPortalController::class, 'timetable']);
    Route::get('announcements', [TeacherPortalController::class, 'announcements']);
});

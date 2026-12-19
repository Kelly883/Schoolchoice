<?php

use Illuminate\Support\Facades\Route;
use App\Features\Assignments\Controllers\AdminAssignmentController;
use App\Features\Assignments\Controllers\ParentAssignmentController;
use App\Features\Assignments\Controllers\TeacherAssignmentController;

/*
 * Assignments. Teachers manage only their own assignments for classes
 * they teach; parents read published assignments for their own
 * children; admins have read-only oversight (available even when the
 * module is toggled off). Student endpoints live in StudentPortal.
 */

Route::prefix('teacher')->middleware(['bearer', 'role:teacher'])->group(function () {
    Route::get('assignments', [TeacherAssignmentController::class, 'index']);
    Route::post('assignments', [TeacherAssignmentController::class, 'store'])->middleware('throttle:upload');
    Route::get('assignments/{id}', [TeacherAssignmentController::class, 'show'])->whereNumber('id');
    // POST alias so multipart attachment updates work from forms that
    // cannot send PATCH with files.
    Route::match(['patch', 'post'], 'assignments/{id}', [TeacherAssignmentController::class, 'update'])
        ->whereNumber('id')->middleware('throttle:upload');
    Route::delete('assignments/{id}', [TeacherAssignmentController::class, 'destroy'])->whereNumber('id');
    Route::post('assignments/{id}/publish', [TeacherAssignmentController::class, 'publish'])->whereNumber('id');
    Route::get('assignments/{id}/submissions', [TeacherAssignmentController::class, 'submissions'])->whereNumber('id');
    Route::get('assignments/{id}/attachment', [TeacherAssignmentController::class, 'attachment'])->whereNumber('id');
    Route::post('submissions/{id}/grade', [TeacherAssignmentController::class, 'grade'])->whereNumber('id');
    Route::get('submissions/{id}/file', [TeacherAssignmentController::class, 'submissionFile'])->whereNumber('id');
});

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('assignments', [ParentAssignmentController::class, 'index']);
    Route::get('assignments/{id}', [ParentAssignmentController::class, 'show'])->whereNumber('id');
    Route::get('assignments/{id}/attachment', [ParentAssignmentController::class, 'attachment'])->whereNumber('id');
});

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('assignments', [AdminAssignmentController::class, 'index']);
    Route::get('assignments/{id}', [AdminAssignmentController::class, 'show'])->whereNumber('id');
});

<?php

use Illuminate\Support\Facades\Route;
use App\Features\Classes\Controllers\ClassController;
use App\Features\Classes\Controllers\ClassOptionController;
use App\Features\Classes\Controllers\SubjectController;

// Scoped picker list: admissions officers need class names for the
// admissions filter / conversion picker, but not the full admin
// class record. Read-only, minimal fields.
Route::prefix('admin')
    ->middleware(['bearer', 'role:super_admin,school_admin,admissions_officer'])
    ->group(function () {
        Route::get('class-options', [ClassOptionController::class, 'index']);
    });

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('classes', [ClassController::class, 'index']);
    Route::post('classes', [ClassController::class, 'store']);
    Route::get('classes/{id}', [ClassController::class, 'show'])->whereNumber('id');
    Route::put('classes/{id}', [ClassController::class, 'update'])->whereNumber('id');
    Route::delete('classes/{id}', [ClassController::class, 'destroy'])->whereNumber('id');
    Route::post('classes/{id}/promote/preview', [ClassController::class, 'promotePreview'])->whereNumber('id');
    Route::post('classes/{id}/promote', [ClassController::class, 'promote'])->whereNumber('id');

    Route::get('subjects', [SubjectController::class, 'index']);
    Route::post('subjects', [SubjectController::class, 'store']);
    Route::get('subjects/{id}', [SubjectController::class, 'show'])->whereNumber('id');
    Route::put('subjects/{id}', [SubjectController::class, 'update'])->whereNumber('id');
    Route::delete('subjects/{id}', [SubjectController::class, 'destroy'])->whereNumber('id');
});

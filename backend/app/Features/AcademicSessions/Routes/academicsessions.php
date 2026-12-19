<?php

use Illuminate\Support\Facades\Route;
use App\Features\AcademicSessions\Controllers\AcademicSessionController;
use App\Features\AcademicSessions\Controllers\TermController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('academic-sessions', [AcademicSessionController::class, 'index']);
    Route::post('academic-sessions', [AcademicSessionController::class, 'store']);
    Route::get('academic-sessions/{id}', [AcademicSessionController::class, 'show'])->whereNumber('id');
    Route::put('academic-sessions/{id}', [AcademicSessionController::class, 'update'])->whereNumber('id');
    Route::post('academic-sessions/{id}/set-current', [AcademicSessionController::class, 'setCurrent'])->whereNumber('id');
    Route::delete('academic-sessions/{id}', [AcademicSessionController::class, 'destroy'])->whereNumber('id');

    Route::get('terms', [TermController::class, 'index']);
    Route::post('terms', [TermController::class, 'store']);
    Route::get('terms/{id}', [TermController::class, 'show'])->whereNumber('id');
    Route::put('terms/{id}', [TermController::class, 'update'])->whereNumber('id');
    Route::post('terms/{id}/set-current', [TermController::class, 'setCurrent'])->whereNumber('id');
    Route::delete('terms/{id}', [TermController::class, 'destroy'])->whereNumber('id');
});

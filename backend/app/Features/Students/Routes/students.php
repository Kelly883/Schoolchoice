<?php

use Illuminate\Support\Facades\Route;
use App\Features\Students\Controllers\StudentController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('students', [StudentController::class, 'index']);
    Route::post('students', [StudentController::class, 'store']);
    Route::post('students/import', [StudentController::class, 'import'])
        ->middleware('throttle:upload');
    Route::get('students/{id}', [StudentController::class, 'show'])->whereNumber('id');
    Route::put('students/{id}', [StudentController::class, 'update'])->whereNumber('id');
    Route::delete('students/{id}', [StudentController::class, 'destroy'])->whereNumber('id');
    Route::post('students/{id}/account', [StudentController::class, 'provisionAccount'])->whereNumber('id')
        ->middleware('throttle:account-provision');
    Route::delete('students/{id}/account', [StudentController::class, 'unlinkAccount'])->whereNumber('id');
});

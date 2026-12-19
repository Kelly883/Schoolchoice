<?php

use Illuminate\Support\Facades\Route;
use App\Features\Teachers\Controllers\TeacherController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('teachers', [TeacherController::class, 'index']);
    Route::post('teachers', [TeacherController::class, 'store']);
    Route::get('teachers/{id}', [TeacherController::class, 'show'])->whereNumber('id');
    Route::put('teachers/{id}', [TeacherController::class, 'update'])->whereNumber('id');
    Route::delete('teachers/{id}', [TeacherController::class, 'destroy'])->whereNumber('id');
});

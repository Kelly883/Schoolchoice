<?php

use Illuminate\Support\Facades\Route;
use App\Features\Timetable\Controllers\TimetableController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('timetable', [TimetableController::class, 'adminIndex']);
    Route::post('timetable', [TimetableController::class, 'store']);
    Route::put('timetable/{id}', [TimetableController::class, 'update'])->whereNumber('id');
    Route::delete('timetable/{id}', [TimetableController::class, 'destroy'])->whereNumber('id');
});

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('timetable', [TimetableController::class, 'parentIndex']);
});

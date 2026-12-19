<?php

use Illuminate\Support\Facades\Route;
use App\Features\Attendance\Controllers\AttendanceController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('attendance', [AttendanceController::class, 'index']);
    Route::get('attendance/roster', [AttendanceController::class, 'roster']);
    Route::post('attendance/mark', [AttendanceController::class, 'mark']);
});

// Teachers mark only their own classes (enforced in the controller
// from classes.teacher_id / subjects.teacher_id assignment data).
Route::prefix('teacher')->middleware(['bearer', 'role:teacher'])->group(function () {
    Route::get('classes', [AttendanceController::class, 'teacherClasses']);
    Route::get('attendance/roster', [AttendanceController::class, 'roster']);
    Route::post('attendance/mark', [AttendanceController::class, 'mark']);
});

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('attendance', [AttendanceController::class, 'parentIndex']);
});

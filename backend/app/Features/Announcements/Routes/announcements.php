<?php

use Illuminate\Support\Facades\Route;
use App\Features\Announcements\Controllers\AnnouncementController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('announcements', [AnnouncementController::class, 'index']);
    Route::post('announcements', [AnnouncementController::class, 'store']);
    Route::get('announcements/{id}', [AnnouncementController::class, 'show'])->whereNumber('id');
    Route::put('announcements/{id}', [AnnouncementController::class, 'update'])->whereNumber('id');
    Route::delete('announcements/{id}', [AnnouncementController::class, 'destroy'])->whereNumber('id');
    // Class options for audience targeting.
    Route::get('announcement-classes', [AnnouncementController::class, 'classes']);
});

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('announcements', [AnnouncementController::class, 'parentFeed']);
});

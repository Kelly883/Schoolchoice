<?php

use Illuminate\Support\Facades\Route;
use App\Features\Notifications\Controllers\NotificationController;

// Own notifications + preferences for any authenticated portal role.
// Ownership is enforced in the controller (queries scoped to the caller).
Route::prefix('notifications')->middleware(['bearer'])->group(function () {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('unread-count', [NotificationController::class, 'unread']);
    Route::post('read-all', [NotificationController::class, 'markAllRead']);
    Route::post('{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id');
    Route::get('preferences', [NotificationController::class, 'preferences']);
    Route::put('preferences', [NotificationController::class, 'updatePreferences']);
});

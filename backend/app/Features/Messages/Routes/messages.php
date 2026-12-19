<?php

use Illuminate\Support\Facades\Route;
use App\Features\Messages\Controllers\MessageController;

// In-app parent <-> school messaging (no mail). Same controller serves
// both sides; scoping (own threads vs all threads) is enforced inside.
Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('messages', [MessageController::class, 'index']);
    Route::post('messages', [MessageController::class, 'store'])->middleware('throttle:message-send');
    // The parent directory (names + emails of every parent) is
    // admin-only; this route exists so parents get an explicit 403
    // from the controller guard instead of enumerating it.
    Route::get('messages/parents', [MessageController::class, 'parents']);
    Route::get('messages/{threadId}', [MessageController::class, 'show'])->whereNumber('threadId');
    Route::post('messages/{threadId}/reply', [MessageController::class, 'reply'])->whereNumber('threadId')
        ->middleware('throttle:message-send');
    Route::post('messages/{threadId}/read', [MessageController::class, 'markThreadRead'])->whereNumber('threadId');
});

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('messages', [MessageController::class, 'index']);
    Route::post('messages', [MessageController::class, 'store'])->middleware('throttle:message-send');
    Route::get('messages/parents', [MessageController::class, 'parents']);
    Route::get('messages/{threadId}', [MessageController::class, 'show'])->whereNumber('threadId');
    Route::post('messages/{threadId}/reply', [MessageController::class, 'reply'])->whereNumber('threadId')
        ->middleware('throttle:message-send');
    Route::post('messages/{threadId}/read', [MessageController::class, 'markThreadRead'])->whereNumber('threadId');
});

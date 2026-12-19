<?php

use Illuminate\Support\Facades\Route;
use App\Features\Auth\Controllers\AdminUserController;
use App\Features\Auth\Controllers\AuthController;
use App\Features\Auth\Controllers\OfficerController;

Route::prefix('auth')->group(function () {
    // Register sends verification mail, so it draws on the shared
    // mail-send bucket as well as its own register limiter.
    Route::post('register', [AuthController::class, 'register'])
        ->middleware(['throttle:register', 'throttle:mail-send']);
    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:login');

    Route::post('email/verify', [AuthController::class, 'verifyEmail'])
        ->middleware('throttle:email-verify');
    Route::post('email/resend', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:mail-send');

    Route::post('password/forgot', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:mail-send');
    Route::post('password/reset', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:password-reset');

    Route::middleware('bearer')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::get('profile', [AuthController::class, 'profile']);
        Route::patch('profile', [AuthController::class, 'updateProfile']);
        Route::post('password/change', [AuthController::class, 'changePassword'])
            ->middleware('throttle:password-change');
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('refresh', [AuthController::class, 'refresh']);
    });
});

// Account disablement: admins only.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::post('users/{id}/disable', [AdminUserController::class, 'disable'])->whereNumber('id');
    Route::post('users/{id}/enable', [AdminUserController::class, 'enable'])->whereNumber('id');

    // Officer provisioning (admissions/finance officers only; the
    // controller refuses any other role). Same admin RBAC as above.
    Route::get('officers', [OfficerController::class, 'index']);
    Route::post('officers', [OfficerController::class, 'store'])->middleware('throttle:account-provision');
    Route::patch('officers/{id}', [OfficerController::class, 'update'])->whereNumber('id');
    Route::post('officers/{id}/resend-setup', [OfficerController::class, 'resendSetup'])->whereNumber('id')
        ->middleware('throttle:account-provision');
});

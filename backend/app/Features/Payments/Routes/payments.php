<?php

use Illuminate\Support\Facades\Route;
use App\Features\Payments\Controllers\PaystackController;
use App\Features\Payments\Controllers\FlutterwaveController;
use App\Features\Payments\Controllers\ReceiptController;
use App\Features\Payments\Controllers\RefundController;

Route::prefix('payments')->group(function () {
    // Webhooks (public, signature-verified, throttled).
    Route::middleware('throttle:payment-webhook')->group(function () {
        Route::post('paystack/webhook', [PaystackController::class, 'webhook']);
        Route::post('flutterwave/webhook', [FlutterwaveController::class, 'webhook']);
    });

    // Parents pay their own children's invoices; admin/finance may pay any.
    // Students and teachers are denied.
    Route::middleware(['bearer', 'role:parent,super_admin,school_admin,finance_officer'])->group(function () {
        Route::post('paystack/initialize', [PaystackController::class, 'initialize'])
            ->middleware('throttle:payment-initialize');
        Route::post('paystack/verify', [PaystackController::class, 'verify'])
            ->middleware('throttle:payment-verify');
        Route::post('flutterwave/initialize', [FlutterwaveController::class, 'initialize'])
            ->middleware('throttle:payment-initialize');
        Route::post('flutterwave/verify', [FlutterwaveController::class, 'verify'])
            ->middleware('throttle:payment-verify');
    });
});

// Refunds: parents request/view refunds on their own payments only.
// Named limiters (per authenticated user): requests are money-moving intent.
Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('refunds', [RefundController::class, 'parentIndex']);
    Route::get('refunds/{id}', [RefundController::class, 'parentShow'])->whereNumber('id');
    Route::post('refunds', [RefundController::class, 'parentStore'])
        ->middleware('throttle:refund-request');
});

// Refund queue + decisions, receipts register: finance/admin only.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin,finance_officer'])->group(function () {
    // Read-only receipts register.
    Route::get('receipts', [ReceiptController::class, 'adminIndex']);
    Route::get('receipts/{id}', [ReceiptController::class, 'adminShow'])->whereNumber('id');
    Route::get('refunds', [RefundController::class, 'adminIndex']);
    Route::post('refunds', [RefundController::class, 'adminStore'])
        ->middleware('throttle:refund-request');
    Route::get('refunds/{id}', [RefundController::class, 'adminShow'])->whereNumber('id');
    Route::post('refunds/{id}/approve', [RefundController::class, 'approve'])
        ->whereNumber('id')->middleware('throttle:refund-decision');
    Route::post('refunds/{id}/reject', [RefundController::class, 'reject'])
        ->whereNumber('id')->middleware('throttle:refund-decision');
    Route::post('refunds/{id}/retry', [RefundController::class, 'retry'])
        ->whereNumber('id')->middleware('throttle:refund-decision');
    Route::post('refunds/{id}/refresh', [RefundController::class, 'refresh'])
        ->whereNumber('id')->middleware('throttle:refund-decision');
    // Amount-mismatch resolution (accept gateway amount / mark failed
    // only with explicit proof that no money left).
    Route::post('refunds/{id}/resolve-mismatch', [RefundController::class, 'resolveMismatch'])
        ->whereNumber('id')->middleware('throttle:refund-decision');
    // Flagged payment reconciliations (orphaned gateway successes).
    Route::get('payment-reconciliations', [\App\Features\Payments\Controllers\PaymentController::class, 'reconciliations']);
    Route::post('payment-reconciliations/{id}/resolve', [\App\Features\Payments\Controllers\PaymentController::class, 'resolveReconciliation'])
        ->whereNumber('id')->middleware('throttle:refund-decision');
});

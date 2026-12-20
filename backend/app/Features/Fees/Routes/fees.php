<?php

use Illuminate\Support\Facades\Route;
use App\Features\Fees\Controllers\FeeStructureController;
use App\Features\Fees\Controllers\InvoiceController;
use App\Features\Payments\Controllers\PaymentController;

// Public fee schedule (admissions/fees page).
Route::get('fee-structures', [FeeStructureController::class, 'publicIndex'])
    ->middleware('public-cache');

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin,finance_officer'])->group(function () {
    Route::get('fee-structures', [FeeStructureController::class, 'index']);
    Route::post('fee-structures', [FeeStructureController::class, 'store']);
    Route::get('fee-structures/{id}', [FeeStructureController::class, 'show'])->whereNumber('id');
    Route::put('fee-structures/{id}', [FeeStructureController::class, 'update'])->whereNumber('id');
    Route::delete('fee-structures/{id}', [FeeStructureController::class, 'destroy'])->whereNumber('id');

    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::post('invoices', [InvoiceController::class, 'store']);
    Route::post('invoices/bulk', [InvoiceController::class, 'bulkStore']);
    Route::get('invoices/{id}', [InvoiceController::class, 'show'])->whereNumber('id');

    Route::get('payments', [PaymentController::class, 'index']);
});

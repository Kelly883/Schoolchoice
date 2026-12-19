<?php

use Illuminate\Support\Facades\Route;
use App\Features\Fees\Controllers\InvoiceController;
use App\Features\Parents\Controllers\ParentController;
use App\Features\Payments\Controllers\PaymentController;
use App\Features\Payments\Controllers\ReceiptController;

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('children', [ParentController::class, 'children']);
    Route::get('children/{id}', [ParentController::class, 'child'])->whereNumber('id');
    Route::get('invoices', [InvoiceController::class, 'parentIndex']);
    Route::get('payments', [PaymentController::class, 'parentIndex']);
    Route::get('receipts', [ReceiptController::class, 'parentIndex']);
});

<?php

use Illuminate\Support\Facades\Route;
use App\Features\Fees\Controllers\InvoiceController;
use App\Features\Parents\Controllers\AdminParentController;
use App\Features\Parents\Controllers\ParentController;
use App\Features\Payments\Controllers\PaymentController;
use App\Features\Payments\Controllers\ReceiptController;

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('children', [ParentController::class, 'children']);
    Route::get('children/{id}', [ParentController::class, 'child'])->whereNumber('id');
    Route::get('invoices', [InvoiceController::class, 'parentIndex']);
    Route::get('payments', [PaymentController::class, 'parentIndex']);
    Route::get('children/{id}/report-card', [ParentController::class, 'reportCard'])->whereNumber('id');
    Route::get('receipts', [ReceiptController::class, 'parentIndex']);
    Route::get('receipts/{id}', [ReceiptController::class, 'parentShow'])->whereNumber('id');
});

// Admin parent directory. Account disable/enable uses the existing
// admin/users/{id}/disable|enable endpoints (user_id, not profile id).
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('parents', [AdminParentController::class, 'index']);
    Route::get('parents/{id}', [AdminParentController::class, 'show'])->whereNumber('id');
    Route::patch('parents/{id}', [AdminParentController::class, 'update'])->whereNumber('id');
});

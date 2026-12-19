<?php

use Illuminate\Support\Facades\Route;
use App\Features\Results\Controllers\ResultController;

Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('results', [ResultController::class, 'index']);
    Route::post('results', [ResultController::class, 'store']);
    Route::post('results/bulk', [ResultController::class, 'bulkStore']);
    Route::post('results/publish', [ResultController::class, 'publishBulk']);
    Route::get('results/{id}', [ResultController::class, 'show'])->whereNumber('id');
    Route::put('results/{id}', [ResultController::class, 'update'])->whereNumber('id');
    Route::delete('results/{id}', [ResultController::class, 'destroy'])->whereNumber('id');
    Route::post('results/{id}/publish', [ResultController::class, 'publish'])->whereNumber('id');
    Route::post('results/{id}/unpublish', [ResultController::class, 'unpublish'])->whereNumber('id');
});

Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('results', [ResultController::class, 'parentIndex']);
});

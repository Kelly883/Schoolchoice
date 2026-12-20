<?php

use Illuminate\Support\Facades\Route;
use App\Features\News\Controllers\AdminNewsController;
use App\Features\News\Controllers\NewsController;

// Public reads (unchanged contract).
Route::prefix('news')->middleware('public-cache')->group(function () {
    Route::get('/', [NewsController::class, 'index'])->name('news.index');
    Route::get('/{slug}', [NewsController::class, 'show'])->name('news.show');
});

// Admin CRUD feeding the public endpoints above.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('news', [AdminNewsController::class, 'index']);
    Route::post('news', [AdminNewsController::class, 'store']);
    Route::get('news/{id}', [AdminNewsController::class, 'show'])->whereNumber('id');
    Route::put('news/{id}', [AdminNewsController::class, 'update'])->whereNumber('id');
    Route::delete('news/{id}', [AdminNewsController::class, 'destroy'])->whereNumber('id');
});

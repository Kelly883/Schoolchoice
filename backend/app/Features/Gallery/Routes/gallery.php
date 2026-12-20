<?php

use Illuminate\Support\Facades\Route;
use App\Features\Gallery\Controllers\AdminGalleryController;
use App\Features\Gallery\Controllers\GalleryController;

// Public reads (unchanged contract).
Route::prefix('gallery')->middleware('public-cache')->group(function () {
    Route::get('/', [GalleryController::class, 'index'])->name('gallery.index');
    // Declared before {id} so "featured" is never captured as an id.
    Route::get('/featured', [GalleryController::class, 'featured'])->name('gallery.featured');
    Route::get('/{id}', [GalleryController::class, 'show'])->whereNumber('id')->name('gallery.show');
});

// Admin CRUD feeding the public endpoints above.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('gallery', [AdminGalleryController::class, 'index']);
    Route::post('gallery', [AdminGalleryController::class, 'store']);
    Route::get('gallery/{id}', [AdminGalleryController::class, 'show'])->whereNumber('id');
    Route::put('gallery/{id}', [AdminGalleryController::class, 'update'])->whereNumber('id');
    Route::delete('gallery/{id}', [AdminGalleryController::class, 'destroy'])->whereNumber('id');
});

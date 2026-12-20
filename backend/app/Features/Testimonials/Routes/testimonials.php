<?php

use Illuminate\Support\Facades\Route;
use App\Features\Testimonials\Controllers\AdminTestimonialController;
use App\Features\Testimonials\Controllers\TestimonialController;

// Public homepage testimonials (published only).
Route::get('testimonials', [TestimonialController::class, 'index'])
    ->middleware('public-cache');

// Admin CRUD.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('testimonials', [AdminTestimonialController::class, 'index']);
    Route::post('testimonials', [AdminTestimonialController::class, 'store']);
    Route::get('testimonials/{id}', [AdminTestimonialController::class, 'show'])->whereNumber('id');
    Route::put('testimonials/{id}', [AdminTestimonialController::class, 'update'])->whereNumber('id');
    Route::delete('testimonials/{id}', [AdminTestimonialController::class, 'destroy'])->whereNumber('id');
});

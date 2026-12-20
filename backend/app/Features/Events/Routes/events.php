<?php

use Illuminate\Support\Facades\Route;
use App\Features\Events\Controllers\EventController;
use App\Features\Events\Controllers\EventsController;

// Public reads (unchanged contract).
Route::prefix('events')->middleware('public-cache')->group(function () {
    Route::get('/', [EventsController::class, 'index'])->name('events.index');
    // Declared before {id} so "featured" is never captured as an id.
    Route::get('/featured', [EventsController::class, 'featured'])->name('events.featured');
    Route::get('/{id}', [EventsController::class, 'show'])->whereNumber('id')->name('events.show');
});

// Public school calendar: published events + term/session dates.
Route::get('calendar', [EventController::class, 'publicCalendar'])
    ->middleware('public-cache');

// Admin CRUD feeding the public endpoints above.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('events', [EventController::class, 'index']);
    Route::post('events', [EventController::class, 'store']);
    Route::get('events/{id}', [EventController::class, 'show'])->whereNumber('id');
    Route::put('events/{id}', [EventController::class, 'update'])->whereNumber('id');
    // Multipart updates (image upload) arrive as POST + _method=PUT;
    // Laravel's method spoofing routes them to update() above.
    Route::delete('events/{id}', [EventController::class, 'destroy'])->whereNumber('id');
    // Admin calendar: all events (internal included) + term dates.
    Route::get('calendar', [EventController::class, 'adminCalendar']);
});

// Parent calendar: public events + term dates.
Route::prefix('parent')->middleware(['bearer', 'role:parent'])->group(function () {
    Route::get('calendar', [EventController::class, 'calendar']);
});

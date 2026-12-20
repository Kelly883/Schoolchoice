<?php

use Illuminate\Support\Facades\Route;
use App\Features\Contact\Controllers\AdminEnquiryController;
use App\Features\Contact\Controllers\ContactController;

Route::post('contact', [ContactController::class, 'store'])
    ->middleware('throttle:contact');

// Enquiry inbox: full admins + admissions officers.
Route::prefix('admin')
    ->middleware(['bearer', 'role:super_admin,school_admin,admissions_officer'])
    ->group(function () {
        Route::get('enquiries', [AdminEnquiryController::class, 'index']);
        Route::get('enquiries/{id}', [AdminEnquiryController::class, 'show'])->whereNumber('id');
        Route::patch('enquiries/{id}', [AdminEnquiryController::class, 'update'])->whereNumber('id');
    });

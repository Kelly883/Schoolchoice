<?php

use Illuminate\Support\Facades\Route;
use App\Features\Contact\Controllers\ContactController;

Route::post('contact', [ContactController::class, 'store'])
    ->middleware('throttle:contact');

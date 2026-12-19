<?php

use Illuminate\Support\Facades\Route;
use App\Features\Documents\Controllers\DocumentController;

// Private documents. Every route requires a bearer token; files are
// streamed by the download endpoints after an ownership check and are
// never reachable by a public URL.

Route::prefix('admin')
    ->middleware(['bearer', 'role:super_admin,school_admin,admissions_officer'])
    ->group(function () {
        Route::get('documents', [DocumentController::class, 'adminIndex']);
        Route::post('documents', [DocumentController::class, 'adminStore'])->middleware('throttle:upload');
        Route::get('documents/{id}/download', [DocumentController::class, 'adminDownload'])
            ->whereNumber('id');
        Route::delete('documents/{id}', [DocumentController::class, 'adminDestroy'])
            ->whereNumber('id');
        Route::get('application-documents/{id}/download', [DocumentController::class, 'adminApplicationDocumentDownload'])
            ->whereNumber('id');
        Route::delete('application-documents/{id}', [DocumentController::class, 'adminApplicationDocumentDestroy'])
            ->whereNumber('id');
    });

Route::prefix('parent')
    ->middleware(['bearer', 'role:parent'])
    ->group(function () {
        Route::get('documents', [DocumentController::class, 'parentIndex']);
        Route::post('documents', [DocumentController::class, 'parentStore'])->middleware('throttle:upload');
        Route::get('documents/{id}/download', [DocumentController::class, 'parentDownload'])
            ->whereNumber('id');
        Route::delete('documents/{id}', [DocumentController::class, 'parentDestroy'])
            ->whereNumber('id');
        Route::get('application-documents/{id}/download', [DocumentController::class, 'parentApplicationDocumentDownload'])
            ->whereNumber('id');
    });

<?php

use Illuminate\Support\Facades\Route;
use App\Features\AuditLogs\Controllers\AuditLogController;

// Audit trail is restricted to the two admin roles — finance officers and
// parents must not see who did what across the school.
Route::prefix('admin')->middleware(['bearer', 'role:super_admin,school_admin'])->group(function () {
    Route::get('audit-logs', [AuditLogController::class, 'index']);
});

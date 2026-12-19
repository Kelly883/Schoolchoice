<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Best-effort audit writes: auditing must never break the action. */
trait AuditsActions
{
    protected function auditAction(Request $request, string $action, Model $model, ?array $old = null, ?array $new = null): void
    {
        try {
            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => $action,
                'model_type' => $model::class,
                'model_id' => $model->getKey(),
                'old_values' => $old,
                'new_values' => $new,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }
    }
}

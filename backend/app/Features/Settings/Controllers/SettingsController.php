<?php

namespace App\Features\Settings\Controllers;

use App\Http\Controllers\Controller;
use App\Models\SchoolSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * School profile settings. Read is public (the layouts and any public page
 * can show the school name/contact details); write is admin-only. Every
 * stored field is consumed by the admin/parent layouts.
 */
class SettingsController extends Controller
{
    /**
     * GET settings/school (public)
     */
    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->present(SchoolSetting::current()),
        ]);
    }

    /**
     * PUT admin/settings/school (super_admin, school_admin)
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'school_name' => 'required|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:1000',
        ]);

        if (!empty($validated['contact_email'])) {
            $validated['contact_email'] = strtolower(trim($validated['contact_email']));
        }

        $settings = SchoolSetting::current();
        $old = $settings->only(array_keys($validated));
        $settings->update($validated);

        try {
            \App\Models\AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'settings.school_updated',
                'model_type' => SchoolSetting::class,
                'model_id' => $settings->id,
                'old_values' => $old,
                'new_values' => $validated,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => 'School settings updated.',
            'data' => $this->present($settings->fresh()),
        ]);
    }

    private function present(SchoolSetting $settings): array
    {
        return [
            'school_name' => $settings->school_name,
            'contact_email' => $settings->contact_email,
            'contact_phone' => $settings->contact_phone,
            'address' => $settings->address,
            // Capability flag (config/refunds.php): the frontend hides
            // refund create/approve/retry entry points while refunds
            // are gated off. Read-only refund views stay available.
            'refunds_enabled' => (bool) config('refunds.enabled', false),
            'updated_at' => $settings->updated_at,
        ];
    }
}

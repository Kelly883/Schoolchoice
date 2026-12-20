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
        // Cached public profile (invalidated on admin settings
        // update below). refunds_enabled is config, not settings, so
        // it is always computed fresh over the cached payload.
        $data = \Illuminate\Support\Facades\Cache::remember(
            'settings:school:public',
            now()->addMinutes(5),
            fn () => $this->present(SchoolSetting::current()),
        );
        $data['refunds_enabled'] = (bool) config('refunds.enabled', false);

        return response()->json([
            'success' => true,
            'data' => $data,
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
            // Admissions: application fee (zero/disabled = no fee) and
            // admission-letter branding. Optional so older clients that
            // omit them preserve the stored values.
            'application_fee_enabled' => 'sometimes|boolean',
            'application_fee_amount' => 'sometimes|numeric|min:0|max:99999999.99',
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'regex:/^(https?:\/\/|\/)[^\s]+$/i'],
            'brand_primary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brand_secondary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'admission_letter_body' => 'sometimes|nullable|string|max:5000',
            // Public site: WhatsApp CTA number (international format)
            // and optional map pin. All optional so older clients that
            // omit them preserve the stored values.
            'whatsapp_number' => 'sometimes|nullable|string|max:25',
            'map_latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'map_longitude' => 'sometimes|nullable|numeric|between:-180,180',
            // Assignments module toggle (default on). Optional so
            // older clients that omit it preserve the stored value.
            'assignments_enabled' => 'sometimes|boolean',
            // Storage quotas for authenticated uploads (MB; 0 =
            // unlimited). Optional so older clients preserve them.
            'storage_quota_mb_per_user' => 'sometimes|integer|min:0|max:1048576',
            'storage_quota_mb_school' => 'sometimes|integer|min:0|max:1048576',
            // Tour slot capacity / admission acceptance deadline
            // overrides (null = config/school.php default).
            'tour_capacity_per_slot' => 'sometimes|nullable|integer|min:0|max:10000',
            'admission_acceptance_deadline_days' => 'sometimes|nullable|integer|min:1|max:365',
        ]);

        if (array_key_exists('whatsapp_number', $validated)) {
            $validated['whatsapp_number'] = $this->normaliseWhatsapp($validated['whatsapp_number']);
        }

        // Coordinates are a pair: validate the merged state so a
        // partial update cannot leave a lone latitude/longitude.
        $settings = SchoolSetting::current();
        $latitude = array_key_exists('map_latitude', $validated)
            ? $validated['map_latitude'] : $settings->map_latitude;
        $longitude = array_key_exists('map_longitude', $validated)
            ? $validated['map_longitude'] : $settings->map_longitude;
        if (($latitude === null) !== ($longitude === null)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'map_latitude' => ['Enter both map latitude and longitude, or clear both.'],
                'map_longitude' => ['Enter both map latitude and longitude, or clear both.'],
            ]);
        }

        if (!empty($validated['contact_email'])) {
            $validated['contact_email'] = strtolower(trim($validated['contact_email']));
        }

        $old = $settings->only(array_keys($validated));
        $settings->update($validated);
        \Illuminate\Support\Facades\Cache::forget('settings:school:public');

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
            // Assignments module toggle; null (pre-column row) = on.
            'assignments_enabled' => $settings->assignments_enabled !== false,
            // Application fee as configured by the admin; the amount
            // actually charged is snapshotted per application at
            // submission, so changing this never reprices an existing
            // application's invoice.
            'application_fee_enabled' => (bool) $settings->application_fee_enabled,
            'application_fee_amount' => number_format((float) ($settings->application_fee_amount ?? 0), 2, '.', ''),
            'application_fee_required' => $settings->applicationFeeKobo() > 0,
            'logo_url' => $settings->logo_url,
            'brand_primary_color' => $settings->brand_primary_color,
            'brand_secondary_color' => $settings->brand_secondary_color,
            'admission_letter_body' => $settings->admission_letter_body,
            // Public-site contact channels. Derived URLs are computed
            // server-side so every client links identically; null =
            // the CTA / map is hidden, never a placeholder.
            'whatsapp_number' => $settings->whatsapp_number,
            'whatsapp_url' => $settings->whatsappUrl(),
            'map_latitude' => $settings->map_latitude !== null ? (float) $settings->map_latitude : null,
            'map_longitude' => $settings->map_longitude !== null ? (float) $settings->map_longitude : null,
            'map_embed_url' => $settings->mapEmbedUrl(),
            'map_link_url' => $settings->mapLinkUrl(),
            'storage_quota_mb_per_user' => (int) ($settings->storage_quota_mb_per_user ?? 200),
            'storage_quota_mb_school' => (int) ($settings->storage_quota_mb_school ?? 5120),
            // Effective values (per-school override or config default).
            'tour_capacity_per_slot' => $settings->tourCapacityPerSlot(),
            'admission_acceptance_deadline_days' => $settings->acceptanceDeadlineDays(),
            'updated_at' => $settings->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Normalise a WhatsApp number to international format
     * (+2348012345678): spaces/dashes/parentheses are stripped, a
     * leading 00 becomes +, and the result must be 8–15 digits not
     * starting with 0 (wa.me requires the country code).
     */
    private function normaliseWhatsapp(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $stripped = preg_replace('/[\s\-()]+/', '', $value);
        if (str_starts_with($stripped, '00')) {
            $stripped = '+' . substr($stripped, 2);
        }

        if (!preg_match('/^\+?[1-9]\d{7,14}$/', $stripped)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'whatsapp_number' => ['Enter the WhatsApp number in international format, e.g. +2348012345678.'],
            ]);
        }

        return str_starts_with($stripped, '+') ? $stripped : '+' . $stripped;
    }
}

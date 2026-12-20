<?php

namespace App\Features\Admissions\Controllers;

use App\Features\Notifications\Services\NotificationService;
use App\Http\Controllers\Controller;
use App\Models\SchoolSetting;
use App\Models\SchoolTour;
use App\Support\AuditsActions;
use App\Support\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * School tours. Public booking (POST admissions/tours) plus the admin
 * queue (GET/PATCH admissions/tours[/{id}] and the admin/admissions/
 * tours alias) for full admins + admissions officers.
 *
 * Booking rules: preferred_date must be today or later, preferred_time
 * (when given) must be HH:MM (24h). One non-cancelled booking per
 * email per date (pre-existing rule), and a per date+time capacity
 * (school_settings.tour_capacity_per_slot override, else
 * config/school.php TOUR_CAPACITY_PER_SLOT, default 20; <= 0 =
 * unlimited) counting pending/confirmed/completed tours. Capacity is
 * checked inside a transaction that locks the slot's existing rows,
 * and staff may pass override_capacity=true on PATCH to force a
 * reschedule/confirmation into a full slot.
 */
class TourController extends Controller
{
    use AuditsActions;

    public const STATUSES = ['pending', 'confirmed', 'completed', 'cancelled'];

    /**
     * Admin list: ?search (name/email/phone), ?status, ?date (exact),
     * ?date_from/?date_to. Paginated (per_page 1..100, default 20) —
     * this endpoint is new, so there is no legacy shape to preserve.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
            'date' => 'nullable|date',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = SchoolTour::query()
            ->orderBy('preferred_date')->orderBy('preferred_time')->orderBy('id');
        ListQuery::applySearch($query, $request, ['parent_name', 'email', 'phone']);
        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (!empty($validated['date'])) {
            $query->whereDate('preferred_date', $validated['date']);
        }
        if (!empty($validated['date_from'])) {
            $query->whereDate('preferred_date', '>=', $validated['date_from']);
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('preferred_date', '<=', $validated['date_to']);
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate($validated['per_page'] ?? 20),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $tour = SchoolTour::find($id);
        if (!$tour) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $tour]);
    }

    /** Book a tour (public). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'parent_name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'required|string|max:20',
            'preferred_date' => 'required|date|after_or_equal:today',
            'preferred_time' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'notes' => 'nullable|string|max:2000',
        ], [
            'preferred_date.after_or_equal' => 'Please choose a tour date that is today or later.',
            'preferred_time.regex' => 'Please enter the preferred time as HH:MM (24-hour), e.g. 10:30.',
        ]);

        $validated['email'] = strtolower(trim($validated['email']));
        $validated['preferred_time'] = $validated['preferred_time'] ?? null;

        $tour = DB::transaction(function () use ($validated) {
            // One non-cancelled booking per email per date.
            $existing = SchoolTour::where('email', $validated['email'])
                ->whereDate('preferred_date', $validated['preferred_date'])
                ->where('status', '!=', 'cancelled')
                ->lockForUpdate()
                ->first();
            if ($existing) {
                throw ValidationException::withMessages([
                    'preferred_date' => ['You already have a tour booked for this date.'],
                ]);
            }

            $this->assertSlotCapacity(
                $validated['preferred_date'],
                $validated['preferred_time'],
                excludeTourId: null,
                override: false,
            );

            return SchoolTour::create([...$validated, 'status' => 'pending']);
        });

        app(NotificationService::class)->tourBooked($tour);
        $this->auditAction($request, 'tour.booked', $tour, null, [
            'email' => $tour->email,
            'preferred_date' => $tour->preferred_date?->toDateString(),
            'preferred_time' => $tour->preferred_time,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tour booked successfully.',
            'data' => $tour,
        ], 201);
    }

    /**
     * Admin update: status and/or reschedule (preferred_date /
     * preferred_time) and/or notes. Rescheduling re-validates the
     * date/time, the one-per-email-per-date rule and slot capacity
     * (override_capacity=true forces past a full slot). The booker is
     * emailed on confirm/cancel/reschedule.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $tour = SchoolTour::find($id);
        if (!$tour) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'status' => 'sometimes|in:' . implode(',', self::STATUSES),
            'preferred_date' => 'sometimes|date|after_or_equal:today',
            'preferred_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'notes' => 'nullable|string|max:2000',
            'override_capacity' => 'sometimes|boolean',
        ], [
            'preferred_date.after_or_equal' => 'Please choose a tour date that is today or later.',
            'preferred_time.regex' => 'Please enter the preferred time as HH:MM (24-hour), e.g. 10:30.',
        ]);

        $old = $tour->only(['status', 'preferred_date', 'preferred_time', 'notes']);
        $old['preferred_date'] = $tour->preferred_date?->toDateString();

        $newDate = $validated['preferred_date'] ?? $old['preferred_date'];
        $newTime = array_key_exists('preferred_time', $validated)
            ? $validated['preferred_time'] : $tour->preferred_time;
        $newStatus = $validated['status'] ?? $tour->status;
        $rescheduled = $newDate !== $old['preferred_date'] || $newTime !== $tour->preferred_time;
        $statusChanged = $newStatus !== $tour->status;

        DB::transaction(function () use ($tour, $validated, $newDate, $newTime, $newStatus, $rescheduled, $request) {
            $locked = SchoolTour::whereKey($tour->id)->lockForUpdate()->first() ?? $tour;

            if ($newStatus !== 'cancelled' && ($rescheduled || $locked->status === 'cancelled')) {
                $duplicate = SchoolTour::where('email', $locked->email)
                    ->whereDate('preferred_date', $newDate)
                    ->where('status', '!=', 'cancelled')
                    ->whereKeyNot($locked->id)
                    ->lockForUpdate()
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'preferred_date' => ['This booker already has another tour booked for that date.'],
                    ]);
                }
                $this->assertSlotCapacity(
                    $newDate,
                    $newTime,
                    excludeTourId: $locked->id,
                    override: $request->boolean('override_capacity'),
                );
            }

            $locked->update([
                'status' => $newStatus,
                'preferred_date' => $newDate,
                'preferred_time' => $newTime,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $locked->notes,
            ]);
        });

        $tour = $tour->fresh();
        $this->auditAction($request, 'tour.updated', $tour, $old, [
            'status' => $tour->status,
            'preferred_date' => $tour->preferred_date?->toDateString(),
            'preferred_time' => $tour->preferred_time,
            'rescheduled' => $rescheduled,
            'override_capacity' => $request->boolean('override_capacity'),
        ]);

        if ($rescheduled && $tour->status !== 'cancelled') {
            app(NotificationService::class)->tourUpdated($tour, 'rescheduled');
        } elseif ($statusChanged && in_array($tour->status, ['confirmed', 'cancelled', 'completed'], true)) {
            app(NotificationService::class)->tourUpdated($tour, $tour->status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tour updated.',
            'data' => $tour,
        ]);
    }

    /**
     * Per date+time capacity over non-cancelled tours. Tours without
     * a preferred_time share the date's "any time" bucket (null time
     * matches only null time), so a timed slot and untimed bookings
     * do not block each other.
     */
    private function assertSlotCapacity(string $date, ?string $time, ?int $excludeTourId, bool $override): void
    {
        if ($override) {
            return;
        }
        $capacity = SchoolSetting::current()->tourCapacityPerSlot();
        if ($capacity <= 0) {
            return; // unlimited
        }

        $taken = SchoolTour::whereDate('preferred_date', $date)
            ->where('status', '!=', 'cancelled')
            ->when($time === null,
                fn ($q) => $q->whereNull('preferred_time'),
                fn ($q) => $q->where('preferred_time', $time))
            ->when($excludeTourId, fn ($q) => $q->whereKeyNot($excludeTourId))
            // Lock the slot rows, then count in PHP: PostgreSQL
            // forbids FOR UPDATE with aggregate COUNT(*).
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($taken >= $capacity) {
            throw ValidationException::withMessages([
                'preferred_time' => [
                    'That tour time is fully booked (' . $capacity . ' booking(s)). '
                    . 'Please choose another date or time.',
                ],
            ]);
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Tour not found.',
        ], 404);
    }
}

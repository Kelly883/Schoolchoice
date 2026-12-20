<?php

namespace App\Features\Admissions\Controllers;

use App\Features\Admissions\Services\AdmissionsService;
use App\Http\Controllers\Controller;
use App\Models\AdmissionSlot;
use App\Models\Application;
use App\Models\ApplicationScheduleAssignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Entrance exam / interview scheduling (admin). Slots have capacity;
 * assignment is capacity-guarded inside a transaction that locks the
 * slot row, and assigning an applicant to a new slot of the same type
 * cancels their previous active assignment of that type (reschedule).
 */
class ScheduleController extends Controller
{
    public function __construct(private AdmissionsService $admissions) {}

    public function indexSlots(Request $request): JsonResponse
    {
        $query = AdmissionSlot::query()
            ->withCount(['assignments as seats_taken' => fn ($q) => $q
                ->whereIn('status', AdmissionSlot::SEAT_STATUSES)])
            ->orderBy('starts_at');

        if ($request->filled('type')) {
            $query->where('type', $request->query('type'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->get()->map(fn ($s) => $this->admissions->presentSlot($s))->all(),
        ]);
    }

    public function storeSlot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => 'required|in:exam,interview',
            'title' => 'nullable|string|max:255',
            'starts_at' => 'required|date|after:now',
            'ends_at' => 'nullable|date|after:starts_at',
            'venue' => 'required|string|max:255',
            'capacity' => 'required|integer|min:1|max:10000',
            'notes' => 'nullable|string|max:2000',
        ]);

        $slot = AdmissionSlot::create([
            ...$validated,
            'status' => 'active',
            'created_by' => $request->user()->id,
        ]);

        $this->auditSlot('admissions.slot_created', $slot, $request);

        return response()->json([
            'success' => true,
            'data' => $this->admissions->presentSlot($slot),
        ], 201);
    }

    public function updateSlot(Request $request, int $id): JsonResponse
    {
        $slot = AdmissionSlot::find($id);
        if (!$slot) {
            return $this->slotNotFound();
        }

        $validated = $request->validate([
            'title' => 'sometimes|nullable|string|max:255',
            'starts_at' => 'sometimes|date',
            'ends_at' => 'sometimes|nullable|date',
            'venue' => 'sometimes|string|max:255',
            'capacity' => 'sometimes|integer|min:1|max:10000',
            'notes' => 'sometimes|nullable|string|max:2000',
            'status' => 'sometimes|in:active,cancelled',
        ]);

        $startsAt = isset($validated['starts_at'])
            ? \Illuminate\Support\Carbon::parse($validated['starts_at'])
            : $slot->starts_at;
        if (!empty($validated['ends_at'])
            && \Illuminate\Support\Carbon::parse($validated['ends_at'])->lte($startsAt)) {
            return response()->json([
                'success' => false,
                'message' => 'The slot end time must be after its start time.',
            ], 422);
        }

        if (isset($validated['capacity']) && $validated['capacity'] < $slot->seatsTaken()) {
            return response()->json([
                'success' => false,
                'message' => 'Capacity cannot be lower than the ' . $slot->seatsTaken() . ' seat(s) already taken.',
            ], 422);
        }

        $released = collect();
        DB::transaction(function () use ($slot, $validated, &$released) {
            $slot->update($validated);
            if (($validated['status'] ?? null) === 'cancelled') {
                // Cancelling a slot releases its applicants.
                $released = $slot->assignments()->where('status', 'assigned')->get();
                $slot->assignments()->where('status', 'assigned')
                    ->update(['status' => 'cancelled']);
            }
        });
        foreach ($released as $assignment) {
            app(\App\Features\Notifications\Services\NotificationService::class)
                ->scheduleAssignmentChanged($assignment->fresh());
        }

        $this->auditSlot('admissions.slot_updated', $slot->fresh(), $request, array_keys($validated));

        return response()->json([
            'success' => true,
            'data' => $this->admissions->presentSlot($slot->fresh()),
        ]);
    }

    /**
     * Assign (or reschedule) an applicant into a slot. Capacity is
     * enforced under a row lock; a full slot returns 422 and changes
     * nothing. Re-assigning to the same slot is a no-op revival.
     */
    public function assign(Request $request, int $applicationId): JsonResponse
    {
        $application = Application::find($applicationId);
        if (!$application) {
            return response()->json(['success' => false, 'message' => 'Application not found.'], 404);
        }

        $validated = $request->validate([
            'slot_id' => 'required|integer|exists:admission_slots,id',
            'notes' => 'nullable|string|max:2000',
            'notify' => 'sometimes|boolean',
        ]);

        if (in_array($application->status, ['rejected', 'enrolled'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'A ' . $application->status . ' application cannot be scheduled.',
            ], 422);
        }
        if (!$this->admissions->feeSettled($application)) {
            $fee = $this->admissions->feeStatus($application);

            return response()->json([
                'success' => false,
                'message' => 'The application fee (NGN ' . $fee['balance'] . ' outstanding) must be paid before scheduling.',
            ], 422);
        }

        $result = DB::transaction(function () use ($application, $validated, $request) {
            $slot = AdmissionSlot::whereKey($validated['slot_id'])->lockForUpdate()->first();
            if (!$slot || $slot->status !== 'active') {
                return ['error' => 'This slot is not active.'];
            }

            $existing = ApplicationScheduleAssignment::where('application_id', $application->id)
                ->where('slot_id', $slot->id)
                ->lockForUpdate()
                ->first();

            $alreadySeated = $existing && in_array($existing->status, AdmissionSlot::SEAT_STATUSES, true);
            if (!$alreadySeated && $slot->seatsTaken() >= $slot->capacity) {
                return ['error' => 'This slot is full (' . $slot->capacity . ' seat(s)).'];
            }

            // Reschedule semantics: one active assignment per type.
            ApplicationScheduleAssignment::where('application_id', $application->id)
                ->where('status', 'assigned')
                ->whereHas('slot', fn ($q) => $q->where('type', $slot->type))
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
                ->update(['status' => 'cancelled']);

            if ($existing) {
                $existing->update([
                    'status' => 'assigned',
                    'assigned_by' => $request->user()->id,
                    'assigned_at' => now(),
                    'notes' => $validated['notes'] ?? $existing->notes,
                ]);
                $assignment = $existing->fresh();
            } else {
                $assignment = ApplicationScheduleAssignment::create([
                    'application_id' => $application->id,
                    'slot_id' => $slot->id,
                    'status' => 'assigned',
                    'assigned_by' => $request->user()->id,
                    'assigned_at' => now(),
                    'notes' => $validated['notes'] ?? null,
                ]);
            }

            // Status transition (approved applicants keep their
            // decision status; scheduling is then informational).
            if (!in_array($application->status, ['approved', 'enrolled'], true)) {
                $application->update([
                    'status' => $slot->type === 'exam' ? 'exam_scheduled' : 'interview_scheduled',
                ]);
            }

            return ['assignment' => $assignment->load('slot'), 'slot' => $slot];
        });

        if (isset($result['error'])) {
            return response()->json(['success' => false, 'message' => $result['error']], 422);
        }

        $assignment = $result['assignment'];
        $this->admissions->audit('admissions.applicant_scheduled', $application, $request->user()->id, [
            'slot_id' => $assignment->slot_id,
            'type' => $assignment->slot?->type,
            'starts_at' => $assignment->slot?->starts_at?->toIso8601String(),
            'venue' => $assignment->slot?->venue,
        ], $request);

        if ($request->boolean('notify', true)) {
            $slot = $assignment->slot;
            $message = $this->admissions->templateMessage($application->fresh(), 'schedule');
            $body = $message['body'] . "\n\n"
                . ucfirst((string) $slot?->type) . ': '
                . ($slot?->starts_at?->format('l, j F Y \a\t g:i A') ?? '')
                . ($slot?->venue ? ' at ' . $slot->venue : '') . '.';
            $this->admissions->communicate($application, $request->user(), $message['subject'], $body, 'schedule');
        }

        return response()->json([
            'success' => true,
            'data' => [
                'assignment' => $this->admissions->presentAssignment($assignment),
                'application' => $this->admissions->present($application->fresh(), admin: true),
            ],
        ], 201);
    }

    /** Update an assignment outcome (completed / no_show / cancelled / assigned). */
    public function updateAssignment(Request $request, int $assignmentId): JsonResponse
    {
        $assignment = ApplicationScheduleAssignment::with(['slot', 'application'])->find($assignmentId);
        if (!$assignment) {
            return response()->json(['success' => false, 'message' => 'Schedule assignment not found.'], 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', ApplicationScheduleAssignment::STATUSES),
            'notes' => 'nullable|string|max:2000',
        ]);

        $oldStatus = $assignment->status;
        $error = DB::transaction(function () use ($assignment, $validated) {
            $slot = AdmissionSlot::whereKey($assignment->slot_id)->lockForUpdate()->first();
            $locked = ApplicationScheduleAssignment::whereKey($assignment->id)->lockForUpdate()->first();

            // Re-activating a cancelled assignment consumes a seat again.
            if ($validated['status'] === 'assigned'
                && !in_array($locked->status, AdmissionSlot::SEAT_STATUSES, true)
                && $slot && $slot->seatsTaken() >= $slot->capacity) {
                return 'This slot is full (' . $slot->capacity . ' seat(s)).';
            }

            $locked->update([
                'status' => $validated['status'],
                'notes' => $validated['notes'] ?? $locked->notes,
            ]);

            // If the applicant's scheduled status no longer has any
            // active assignment behind it, fall back to under_review.
            $application = $locked->application;
            if ($validated['status'] === 'cancelled'
                && in_array($application->status, ['exam_scheduled', 'interview_scheduled'], true)
                && !$application->scheduleAssignments()->where('status', 'assigned')->exists()) {
                $application->update(['status' => 'under_review']);
            }

            return null;
        });

        if ($error) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        $assignment = $assignment->fresh(['slot', 'application']);
        if ($oldStatus !== $assignment->status
            && in_array($assignment->status, ['cancelled', 'no_show'], true)) {
            app(\App\Features\Notifications\Services\NotificationService::class)
                ->scheduleAssignmentChanged($assignment);
        }
        $this->admissions->audit('admissions.schedule_assignment_updated', $assignment->application, $request->user()->id, [
            'assignment_id' => $assignment->id,
            'slot_id' => $assignment->slot_id,
            'status' => $assignment->status,
        ], $request);

        return response()->json([
            'success' => true,
            'data' => $this->admissions->presentAssignment($assignment),
        ]);
    }

    private function auditSlot(string $action, AdmissionSlot $slot, Request $request, array $fields = []): void
    {
        try {
            \App\Models\AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => $action,
                'model_type' => AdmissionSlot::class,
                'model_id' => $slot->id,
                'new_values' => [
                    'type' => $slot->type,
                    'starts_at' => $slot->starts_at?->toIso8601String(),
                    'venue' => $slot->venue,
                    'capacity' => $slot->capacity,
                    'status' => $slot->status,
                    'fields' => $fields,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }
    }

    private function slotNotFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Admission slot not found.'], 404);
    }
}

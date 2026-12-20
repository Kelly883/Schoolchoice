<?php

namespace App\Features\Classes\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\SchoolClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin classes. Delete is guarded (422) while students, subjects or
 * attendance records reference the class.
 */
class ClassController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SchoolClass::with(['teacher.user', 'academicSession'])
            ->withCount('students')
            ->orderBy('name')->orderBy('section');

        if ($request->filled('academic_session_id')) {
            $query->where('academic_session_id', (int) $request->query('academic_session_id'));
        }
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . trim((string) $request->query('search')) . '%');
        }

        // Legacy default: full array (cap 1000). ?per_page/?page: paginator.
        $classes = ListQuery::run($query, $request, 1000,
            fn (SchoolClass $c) => PeoplePresenter::schoolClass($c));

        return response()->json(['success' => true, 'data' => $classes]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $class = SchoolClass::create($validated);
        $class->load(['teacher.user', 'academicSession'])->loadCount('students');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::schoolClass($class),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $class = SchoolClass::with(['teacher.user', 'academicSession'])
            ->withCount('students')->find($id);
        if (!$class) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::schoolClass($class),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $class = SchoolClass::find($id);
        if (!$class) {
            return $this->notFound();
        }

        $class->update($request->validate($this->rules(partial: true)));
        $class->load(['teacher.user', 'academicSession'])->loadCount('students');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::schoolClass($class->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $class = SchoolClass::find($id);
        if (!$class) {
            return $this->notFound();
        }

        $dependents = [];
        if ($class->students()->exists()) {
            $dependents[] = 'students';
        }
        if ($class->subjects()->exists()) {
            $dependents[] = 'subjects';
        }
        if (\App\Models\Attendance::where('class_id', $class->id)->exists()) {
            $dependents[] = 'attendance records';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This class cannot be deleted because '
                    . implode(', ', $dependents) . ' reference it.',
            ], 422);
        }

        $class->delete();

        return response()->json(['success' => true, 'message' => 'Class deleted.']);
    }

    /**
     * POST admin/classes/{id}/promote/preview {target_class_id, student_ids?}
     * Dry-run of promotion: who would move, who would be skipped and
     * why, and whether the target class capacity (classes.capacity,
     * when set) would be exceeded. Mutates nothing.
     */
    public function promotePreview(Request $request, int $id): JsonResponse
    {
        $plan = $this->promotionPlan($request, $id);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }

        return response()->json(['success' => true, 'data' => $this->presentPlan($plan, preview: true)]);
    }

    /**
     * POST admin/classes/{id}/promote {target_class_id, student_ids?}
     * Move active students (all of them, or the listed subset) from
     * this class to the target class. Guards: same class 422, target
     * capacity exceeded 422 (nothing moves). Idempotent-ish: re-running
     * after a successful promotion moves nobody and reports the
     * already-moved students as skipped. Audited.
     */
    public function promote(Request $request, int $id): JsonResponse
    {
        $plan = $this->promotionPlan($request, $id);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }
        if ($plan['would_exceed_capacity']) {
            return response()->json([
                'success' => false,
                'message' => 'The target class capacity (' . $plan['target_capacity']
                    . ') would be exceeded: it already has ' . $plan['target_active_count']
                    . ' active student(s) and ' . count($plan['eligible']) . ' would move in.',
                'data' => $this->presentPlan($plan, preview: true),
            ], 422);
        }

        $movedIds = \Illuminate\Support\Facades\DB::transaction(function () use ($plan) {
            $ids = collect($plan['eligible'])->pluck('id')->all();
            if ($ids !== []) {
                \App\Models\Student::whereIn('id', $ids)
                    ->where('class_id', $plan['source']->id)
                    ->where('status', 'active')
                    ->update(array_filter([
                        'class_id' => $plan['target']->id,
                        'academic_session_id' => $plan['target']->academic_session_id,
                    ], fn ($v) => $v !== null));
            }

            return $ids;
        });

        try {
            \App\Models\AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'class.promoted',
                'model_type' => SchoolClass::class,
                'model_id' => $plan['source']->id,
                'old_values' => ['class_id' => $plan['source']->id],
                'new_values' => [
                    'target_class_id' => $plan['target']->id,
                    'moved_student_ids' => $movedIds,
                    'skipped' => $plan['skipped'],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }

        $data = $this->presentPlan($plan, preview: false);
        $data['moved_count'] = count($movedIds);
        $data['moved_student_ids'] = $movedIds;

        return response()->json([
            'success' => true,
            'message' => 'Promoted ' . count($movedIds) . ' student(s).',
            'data' => $data,
        ]);
    }

    /** @return array|JsonResponse plan, or an error response */
    private function promotionPlan(Request $request, int $id): array|JsonResponse
    {
        $source = SchoolClass::find($id);
        if (!$source) {
            return $this->notFound();
        }
        $validated = $request->validate([
            'target_class_id' => 'required|integer|exists:classes,id',
            'student_ids' => 'nullable|array|max:2000',
            'student_ids.*' => 'integer',
        ]);
        $target = SchoolClass::find($validated['target_class_id']);
        if ($target->id === $source->id) {
            return response()->json([
                'success' => false,
                'message' => 'Students cannot be promoted into the same class.',
            ], 422);
        }

        $requestedIds = isset($validated['student_ids'])
            ? collect($validated['student_ids'])->unique()->values()
            : null;

        $eligibleQuery = \App\Models\Student::where('class_id', $source->id)
            ->where('status', 'active')
            ->orderBy('last_name')->orderBy('first_name');
        if ($requestedIds !== null) {
            $eligibleQuery->whereIn('id', $requestedIds);
        }
        $eligible = $eligibleQuery->get();

        $skipped = [];
        if ($requestedIds !== null) {
            $eligibleIds = $eligible->pluck('id');
            foreach ($requestedIds->diff($eligibleIds) as $studentId) {
                $student = \App\Models\Student::find($studentId);
                $skipped[] = [
                    'student_id' => (int) $studentId,
                    'reason' => !$student
                        ? 'not_found'
                        : ((int) $student->class_id === (int) $target->id
                            ? 'already_in_target_class'
                            : ((int) $student->class_id !== (int) $source->id
                                ? 'not_in_source_class'
                                : 'not_active')),
                ];
            }
        }

        $targetActiveCount = \App\Models\Student::where('class_id', $target->id)
            ->where('status', 'active')->count();
        $capacity = $target->capacity !== null ? (int) $target->capacity : null;

        return [
            'source' => $source,
            'target' => $target,
            'eligible' => $eligible,
            'skipped' => $skipped,
            'target_active_count' => $targetActiveCount,
            'target_capacity' => $capacity,
            'would_exceed_capacity' => $capacity !== null
                && ($targetActiveCount + $eligible->count()) > $capacity,
        ];
    }

    private function presentPlan(array $plan, bool $preview): array
    {
        return [
            'preview' => $preview,
            'source_class_id' => $plan['source']->id,
            'target_class_id' => $plan['target']->id,
            'eligible_count' => $plan['eligible']->count(),
            'eligible_students' => $plan['eligible']->map(fn ($s) => [
                'id' => $s->id,
                'name' => trim($s->first_name . ' ' . $s->last_name),
                'admission_number' => $s->admission_number,
            ])->values(),
            'skipped_count' => count($plan['skipped']),
            'skipped' => $plan['skipped'],
            'target_active_count' => $plan['target_active_count'],
            'target_capacity' => $plan['target_capacity'],
            'would_exceed_capacity' => $plan['would_exceed_capacity'],
        ];
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => "{$required}|string|max:100",
            'section' => 'nullable|string|max:50',
            'teacher_id' => 'nullable|integer|exists:teachers,id',
            'academic_session_id' => 'nullable|integer|exists:academic_sessions,id',
            'capacity' => 'nullable|integer|min:1|max:10000',
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Class not found.'], 404);
    }
}

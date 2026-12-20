<?php

namespace App\Features\Timetable\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Weekly class timetable. Admins manage entries; parents can only see the
 * timetable of classes their own children belong to.
 */
class TimetableController extends Controller
{
    /**
     * GET admin/timetable (?class_id=)
     * Includes class/subject/teacher reference lists so the admin form does
     * not depend on other features' endpoints.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $request->validate([
            'class_id' => 'nullable|integer|exists:classes,id',
        ]);

        $entriesQuery = TimetableEntry::with(['schoolClass', 'subject', 'teacher.user'])
            ->when($request->filled('class_id'), fn ($q) => $q->where('class_id', (int) $request->query('class_id')))
            ->orderBy('class_id')
            ->orderBy('day_of_week')
            ->orderBy('start_time');
        $search = ListQuery::searchTerm($request);
        if ($search !== null) {
            $like = '%' . addcslashes(strtolower($search), '%_\\') . '%';
            $entriesQuery->where(function ($q) use ($like) {
                $q->whereHas('subject', fn ($s) => $s->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
                    ->orWhereHas('schoolClass', fn ($c) => $c->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
                    ->orWhereHas('teacher.user', fn ($u) => $u->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
                    ->orWhereRaw("LOWER(COALESCE(room, '')) LIKE ? ESCAPE '\\'", [$like]);
            });
        }
        // Legacy default: entries capped at 1000 as a plain array;
        // ?per_page/?page paginates entries (reference lists unchanged).
        $entries = ListQuery::run($entriesQuery, $request, 1000,
            fn (TimetableEntry $entry) => $this->present($entry));

        return response()->json([
            'success' => true,
            'data' => [
                'entries' => $entries,
                'classes' => SchoolClass::orderBy('name')->get(['id', 'name', 'section'])
                    ->map(fn (SchoolClass $class) => [
                        'id' => $class->id,
                        'name' => trim($class->name . ' ' . ($class->section ?? '')),
                    ]),
                'subjects' => Subject::orderBy('name')->get(['id', 'name', 'code']),
                'teachers' => Teacher::with('user:id,name')->get()
                    ->map(fn (Teacher $teacher) => [
                        'id' => $teacher->id,
                        'name' => $teacher->user->name ?? ('Teacher #' . $teacher->id),
                    ]),
            ],
        ]);
    }

    /**
     * POST admin/timetable
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateEntry($request);
        $this->assertNoOverlap($validated);

        $entry = TimetableEntry::create($validated);
        $entry->load(['schoolClass', 'subject', 'teacher.user']);

        return response()->json([
            'success' => true,
            'message' => 'Timetable entry created.',
            'data' => $this->present($entry),
        ], 201);
    }

    /**
     * PUT admin/timetable/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $entry = TimetableEntry::find($id);
        if (!$entry) {
            return $this->notFound();
        }

        $validated = $this->validateEntry($request);
        $this->assertNoOverlap($validated, $entry->id);

        $entry->update($validated);
        $entry->load(['schoolClass', 'subject', 'teacher.user']);

        return response()->json([
            'success' => true,
            'message' => 'Timetable entry updated.',
            'data' => $this->present($entry),
        ]);
    }

    /**
     * DELETE admin/timetable/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        $entry = TimetableEntry::find($id);
        if (!$entry) {
            return $this->notFound();
        }

        $entry->delete();

        return response()->json([
            'success' => true,
            'message' => 'Timetable entry deleted.',
        ]);
    }

    /**
     * GET parent/timetable (?class_id=)
     * Without a class filter, returns entries for every class the caller's
     * children are in. A class_id belonging to no child of the caller is
     * refused (403) rather than leaking another class's timetable.
     */
    public function parentIndex(Request $request): JsonResponse
    {
        $request->validate([
            'class_id' => 'nullable|integer',
        ]);

        $parent = $request->user()->parentProfile;
        $children = $parent ? $parent->children()->with('class')->get() : collect();
        $ownClassIds = $children->pluck('class_id')->filter()->unique()->values();

        if ($request->filled('class_id')) {
            $classId = (int) $request->query('class_id');
            if (!$ownClassIds->contains($classId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You can only view the timetable for your own children\'s classes.',
                    'code' => 'FORBIDDEN',
                ], 403);
            }
            $ownClassIds = collect([$classId]);
        }

        $entries = $ownClassIds->isEmpty()
            ? collect()
            : TimetableEntry::with(['schoolClass', 'subject', 'teacher.user'])
                ->whereIn('class_id', $ownClassIds)
                ->orderBy('class_id')
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get()
                ->map(fn (TimetableEntry $entry) => $this->present($entry));

        return response()->json([
            'success' => true,
            'data' => [
                'children' => $children->map(fn ($child) => [
                    'id' => $child->id,
                    'first_name' => $child->first_name,
                    'last_name' => $child->last_name,
                    'class_id' => $child->class_id,
                    'class_name' => $child->class
                        ? trim($child->class->name . ' ' . ($child->class->section ?? ''))
                        : null,
                ])->values(),
                'entries' => $entries->values(),
            ],
        ]);
    }

    private function validateEntry(Request $request): array
    {
        return $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'teacher_id' => 'nullable|integer|exists:teachers,id',
            'day_of_week' => 'required|integer|min:1|max:7',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'room' => 'nullable|string|max:100',
        ]);
    }

    /**
     * A class cannot have two lessons at overlapping times on the same day,
     * and a teacher cannot be double-booked across classes.
     */
    private function assertNoOverlap(array $validated, ?int $ignoreId = null): void
    {
        $overlap = TimetableEntry::where('class_id', $validated['class_id'])
            ->where('day_of_week', $validated['day_of_week'])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('start_time', '<', $validated['end_time'] . ':00')
            ->where('end_time', '>', $validated['start_time'] . ':00')
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages([
                'start_time' => ['This class already has a lesson overlapping that time on the selected day.'],
            ]);
        }

        // A teacher cannot teach two classes at once either.
        if (!empty($validated['teacher_id'])) {
            $teacherOverlap = TimetableEntry::where('teacher_id', $validated['teacher_id'])
                ->where('day_of_week', $validated['day_of_week'])
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('start_time', '<', $validated['end_time'] . ':00')
                ->where('end_time', '>', $validated['start_time'] . ':00')
                ->exists();
            if ($teacherOverlap) {
                throw ValidationException::withMessages([
                    'teacher_id' => ['This teacher already has a lesson overlapping that time on the selected day.'],
                ]);
            }
        }
    }

    private function present(TimetableEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'class_id' => $entry->class_id,
            'class_name' => $entry->schoolClass
                ? trim($entry->schoolClass->name . ' ' . ($entry->schoolClass->section ?? ''))
                : null,
            'subject_id' => $entry->subject_id,
            'subject_name' => $entry->subject->name ?? null,
            'teacher_id' => $entry->teacher_id,
            'teacher_name' => $entry->teacher?->user?->name,
            'day_of_week' => (int) $entry->day_of_week,
            'start_time' => substr((string) $entry->start_time, 0, 5),
            'end_time' => substr((string) $entry->end_time, 0, 5),
            'room' => $entry->room,
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Timetable entry not found.',
            'code' => 'NOT_FOUND',
        ], 404);
    }
}

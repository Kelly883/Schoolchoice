<?php

namespace App\Features\Attendance\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Attendance marking and views.
 *
 * Teacher marking choice: the schema has no class_teacher pivot, but
 * it does carry teacher-class assignment data — classes.teacher_id
 * (form teacher) and subjects.teacher_id + subjects.class_id (subject
 * teacher). A teacher may therefore mark/view attendance only for
 * classes where they are form teacher or teach a subject; any other
 * class is 403. Admins (super_admin/school_admin) may mark any class.
 *
 * Marking is a bulk upsert keyed by the unique (student_id, date)
 * constraint, so re-marking the same class/date updates statuses in
 * place instead of duplicating rows.
 */
class AttendanceController extends Controller
{
    public const STATUSES = ['present', 'absent', 'late', 'excused'];

    /** Admin list, filterable by class/date/student/date-range. */
    public function index(Request $request): JsonResponse
    {
        $query = Attendance::with('student')->orderByDesc('date')->orderBy('student_id');

        if ($request->filled('class_id')) {
            $query->where('class_id', (int) $request->query('class_id'));
        }
        if ($request->filled('student_id')) {
            $query->where('student_id', (int) $request->query('student_id'));
        }
        if ($request->filled('date')) {
            $query->whereDate('date', $request->query('date'));
        }
        if ($request->filled('from')) {
            $query->whereDate('date', '>=', $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('date', '<=', $request->query('to'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $perPage = min(200, max(1, (int) $request->query('per_page', 50)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Attendance $a) => PeoplePresenter::attendance($a));

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    /** Classes the authenticated teacher may mark attendance for. */
    public function teacherClasses(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $classes = SchoolClass::with('teacher.user')->withCount('students')
            ->whereIn('id', $this->teacherClassIds($teacher))
            ->orderBy('name')->orderBy('section')->get()
            ->map(fn (SchoolClass $c) => PeoplePresenter::schoolClass($c));

        return response()->json(['success' => true, 'data' => $classes]);
    }

    /**
     * Roster for marking: every active student in the class with their
     * recorded status for the date (null when not yet marked).
     * Shared by admin and teacher routes; teachers are scoped.
     */
    public function roster(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'date' => 'required|date',
        ]);

        if ($denied = $this->authorizeClassAccess($request, (int) $validated['class_id'])) {
            return $denied;
        }

        $students = Student::where('class_id', $validated['class_id'])
            ->where('status', 'active')
            ->orderBy('last_name')->orderBy('first_name')->get();

        $marked = Attendance::whereIn('student_id', $students->pluck('id'))
            ->whereDate('date', $validated['date'])
            ->pluck('status', 'student_id');

        return response()->json([
            'success' => true,
            'data' => [
                'class_id' => (int) $validated['class_id'],
                'date' => $validated['date'],
                'students' => $students->map(fn (Student $s) => [
                    'student_id' => $s->id,
                    'name' => trim($s->first_name . ' ' . $s->last_name),
                    'admission_number' => $s->admission_number,
                    'status' => $marked[$s->id] ?? null,
                ])->values(),
            ],
        ]);
    }

    /**
     * Bulk mark/upsert for one class + date. Every student must belong
     * to the class; the whole batch is rejected (422) otherwise, so a
     * partial register is never written.
     */
    public function mark(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'date' => 'required|date|before_or_equal:today',
            'term_id' => 'nullable|integer|exists:terms,id',
            'records' => 'required|array|min:1',
            'records.*.student_id' => 'required|integer|exists:students,id',
            'records.*.status' => 'required|in:' . implode(',', self::STATUSES),
        ]);

        if ($denied = $this->authorizeClassAccess($request, (int) $validated['class_id'])) {
            return $denied;
        }

        $studentIds = collect($validated['records'])->pluck('student_id')->unique();
        $inClass = Student::where('class_id', $validated['class_id'])
            ->whereIn('id', $studentIds)->pluck('id');
        if ($inClass->count() !== $studentIds->count()) {
            throw ValidationException::withMessages([
                'records' => 'Every student in the register must belong to the selected class.',
            ]);
        }

        $termId = $validated['term_id']
            ?? Term::where('is_current', true)->value('id');

        $saved = DB::transaction(function () use ($request, $validated, $termId) {
            $rows = [];
            foreach ($validated['records'] as $record) {
                // whereDate lookup: the date cast serialises differently
                // per driver, so an equality match on the raw value
                // would miss the existing row and violate the unique
                // (student_id, date) constraint on re-marking.
                $attendance = Attendance::where('student_id', $record['student_id'])
                    ->whereDate('date', $validated['date'])
                    ->first() ?? new Attendance([
                        'student_id' => $record['student_id'],
                        'date' => $validated['date'],
                    ]);
                $attendance->fill([
                    'class_id' => $validated['class_id'],
                    'status' => $record['status'],
                    'term_id' => $termId,
                    'recorded_by' => $request->user()->id,
                    'recorded_at' => now(),
                ])->save();
                $rows[] = $attendance;
            }

            return $rows;
        });

        // Absent students' parents are notified (deduped per day in
        // the notification service, so re-marking never spams).
        foreach ($saved as $attendance) {
            if ($attendance->status === 'absent') {
                app(\App\Features\Notifications\Services\NotificationService::class)
                    ->attendanceAbsent($attendance);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Attendance saved for ' . count($saved) . ' student(s).',
            'data' => collect($saved)->map(fn (Attendance $a) => PeoplePresenter::attendance($a))->values(),
        ]);
    }

    /**
     * Parent view: own children's attendance only, with a per-child
     * summary. Asking for a child that is not theirs is a 404 (the
     * record's existence is not confirmed).
     */
    public function parentIndex(Request $request): JsonResponse
    {
        $children = $request->user()->parentProfile?->children()
            ->with('class')->orderBy('first_name')->get() ?? collect();

        if ($request->filled('student_id')) {
            $children = $children->where('id', (int) $request->query('student_id'))->values();
            if ($children->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Child not found.',
                ], 404);
            }
        }

        $from = $request->query('from');
        $to = $request->query('to');

        $data = $children->map(function (Student $child) use ($from, $to) {
            $query = Attendance::where('student_id', $child->id)->orderByDesc('date');
            if ($from) {
                $query->whereDate('date', '>=', $from);
            }
            if ($to) {
                $query->whereDate('date', '<=', $to);
            }
            $records = $query->limit(200)->get();

            $counts = array_fill_keys(self::STATUSES, 0);
            foreach ($records as $record) {
                if (isset($counts[$record->status])) {
                    $counts[$record->status]++;
                }
            }
            $total = array_sum($counts);

            return [
                'student' => PeoplePresenter::student($child),
                'summary' => [
                    'total_marked' => $total,
                    'counts' => $counts,
                    // Late still counts as attended.
                    'attendance_percentage' => $total > 0
                        ? round((($counts['present'] + $counts['late']) / $total) * 100, 1)
                        : null,
                ],
                'records' => $records->map(fn (Attendance $a) => PeoplePresenter::attendance($a))->values(),
            ];
        })->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    // ------------------------------------------------------------------

    private function teacherProfile(Request $request): ?Teacher
    {
        return Teacher::where('user_id', $request->user()->id)->first();
    }

    /** @return int[] class ids the teacher is form/subject teacher for */
    private function teacherClassIds(Teacher $teacher): array
    {
        $formClasses = SchoolClass::where('teacher_id', $teacher->id)->pluck('id');
        $subjectClasses = Subject::where('teacher_id', $teacher->id)
            ->whereNotNull('class_id')->pluck('class_id');

        return $formClasses->merge($subjectClasses)->unique()->values()->all();
    }

    /**
     * Null when access is allowed, otherwise the denial response.
     * Admins pass; teachers must own the class (see class doc).
     */
    private function authorizeClassAccess(Request $request, int $classId): ?JsonResponse
    {
        if ($request->user()->isAdmin()) {
            return null;
        }

        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        if (!in_array($classId, $this->teacherClassIds($teacher), true)) {
            return response()->json([
                'success' => false,
                'message' => 'You can only mark attendance for classes you teach.',
            ], 403);
        }

        return null;
    }

    private function noTeacherProfile(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'No teacher profile is linked to your account.',
        ], 403);
    }
}

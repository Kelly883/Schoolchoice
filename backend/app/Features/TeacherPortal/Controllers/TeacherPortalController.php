<?php

namespace App\Features\TeacherPortal\Controllers;

use App\Features\Auth\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;
use App\Models\TimetableEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Teacher portal (role:teacher only, enforced in the route file).
 *
 * Scoping model — the schema has no class_teacher pivot, so a teacher's
 * classes are derived from the assignment data that exists:
 *   - form classes:    classes.teacher_id = teacher
 *   - subject classes: subjects.teacher_id = teacher (subjects.class_id)
 * Every endpoint below re-derives that set from the authenticated user's
 * linked teachers record; nothing is taken from client-supplied ids
 * without an ownership check. A teacher-role account with no linked
 * teachers record gets 403 everywhere (same rule as attendance marking).
 *
 * Deliberate boundaries:
 *   - Student payloads are limited to id/name/admission number/gender/
 *     photo/status — never parent contact details, fees or payments.
 *   - Results entered here are always unpublished. Teachers cannot
 *     publish; an admin publishes. Editing an already-published result
 *     is blocked (422) until an admin unpublishes it, so a published
 *     score a parent has seen can never change silently.
 *   - No teacher messaging: parent<->school messaging is admin-owned.
 *   - Attendance roster/mark reuse the existing Attendance feature
 *     routes (teacher/attendance/*); this controller only adds the
 *     summary view on top of the same scoping.
 */
class TeacherPortalController extends Controller
{
    // ------------------------------------------------------------------
    // Profile
    // ------------------------------------------------------------------

    /** GET teacher/me — linked teacher record + user. */
    public function me(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        return response()->json(['success' => true, 'data' => $this->presentProfile($teacher)]);
    }

    /** PATCH teacher/profile — name (users) + phone (teachers) only. */
    public function updateProfile(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:50',
        ]);

        DB::transaction(function () use ($request, $teacher, $validated) {
            if (array_key_exists('name', $validated)) {
                $request->user()->update(['name' => $validated['name']]);
            }
            if (array_key_exists('phone', $validated)) {
                $teacher->update(['phone' => $validated['phone']]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Profile updated.',
            'data' => $this->presentProfile($teacher->fresh()->load('user')),
        ]);
    }

    /**
     * POST teacher/password/change — delegates to the shared auth
     * implementation (current password required, other sessions revoked,
     * current session kept), exactly as the parent portal does.
     */
    public function changePassword(Request $request): JsonResponse
    {
        if (!$this->teacherProfile($request)) {
            return $this->noTeacherProfile();
        }

        return app(AuthController::class)->changePassword($request);
    }

    // ------------------------------------------------------------------
    // Dashboard + classes
    // ------------------------------------------------------------------

    /**
     * GET teacher/dashboard — my classes, today's lessons, and whether
     * today's register is marked for each form class.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $classes = $this->myClasses($teacher);
        $today = now()->toDateString();
        $dayOfWeek = (int) now()->isoWeekday(); // 1 = Monday .. 7 = Sunday

        $todaysLessons = TimetableEntry::with(['schoolClass', 'subject'])
            ->where('teacher_id', $teacher->id)
            ->where('day_of_week', $dayOfWeek)
            ->orderBy('start_time')
            ->get()
            ->map(fn (TimetableEntry $e) => $this->presentTimetableEntry($e))
            ->values();

        $attendanceToday = collect($classes)
            ->filter(fn (array $c) => $c['is_form_class'])
            ->map(function (array $c) use ($today) {
                $marked = Attendance::where('class_id', $c['id'])
                    ->whereDate('date', $today)
                    ->count();

                return [
                    'class_id' => $c['id'],
                    'class_name' => $c['name'],
                    'date' => $today,
                    'marked_count' => $marked,
                    'students_count' => $c['students_count'],
                    'complete' => $marked >= $c['students_count'],
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => $this->presentProfile($teacher),
                'classes' => $classes,
                'today' => [
                    'date' => $today,
                    'day_of_week' => $dayOfWeek,
                    'lessons' => $todaysLessons,
                    'attendance' => $attendanceToday,
                ],
            ],
        ]);
    }

    /**
     * GET teacher/my-classes — form classes + classes where the teacher
     * teaches a subject, with the subjects they teach there and active
     * student counts. (teacher/classes from the Attendance feature stays
     * as the lean attendance-picker list.)
     */
    public function myClassesIndex(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        return response()->json(['success' => true, 'data' => $this->myClasses($teacher)]);
    }

    /** GET teacher/classes/{id} — one own class; foreign class is 403. */
    public function classShow(Request $request, int $id): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }
        if (!in_array($id, $this->teacherClassIds($teacher), true)) {
            return $this->forbiddenClass();
        }

        $class = collect($this->myClasses($teacher))->firstWhere('id', $id);

        return response()->json(['success' => true, 'data' => $class]);
    }

    /**
     * GET teacher/classes/{id}/students — active students of an own
     * class, limited fields only (no parent contact, no fee/payment data).
     */
    public function classStudents(Request $request, int $id): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }
        if (!in_array($id, $this->teacherClassIds($teacher), true)) {
            return $this->forbiddenClass();
        }

        $students = Student::where('class_id', $id)
            ->where('status', 'active')
            ->orderBy('last_name')->orderBy('first_name')
            ->get()
            ->map(fn (Student $s) => $this->presentStudent($s))
            ->values();

        return response()->json(['success' => true, 'data' => $students]);
    }

    // ------------------------------------------------------------------
    // Attendance summary (roster/mark live in the Attendance feature)
    // ------------------------------------------------------------------

    /**
     * GET teacher/attendance/summary (?class_id=&from=&to=)
     * Per-own-class status counts. Defaults to the current term's dates
     * when a current term exists, otherwise all recorded attendance.
     * A foreign class_id is 403, never silently widened.
     */
    public function attendanceSummary(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $validated = $request->validate([
            'class_id' => 'nullable|integer',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        $ownIds = $this->teacherClassIds($teacher);
        if (!empty($validated['class_id'])) {
            if (!in_array((int) $validated['class_id'], $ownIds, true)) {
                return $this->forbiddenClass();
            }
            $ownIds = [(int) $validated['class_id']];
        }

        $from = $validated['from'] ?? null;
        $to = $validated['to'] ?? null;
        if (!$from && !$to) {
            $term = Term::where('is_current', true)->first();
            $from = $term?->start_date?->toDateString();
            $to = $term?->end_date?->toDateString();
        }

        $classes = SchoolClass::whereIn('id', $ownIds)
            ->withCount(['students' => fn ($q) => $q->where('status', 'active')])
            ->orderBy('name')->orderBy('section')->get();

        $data = $classes->map(function (SchoolClass $class) use ($from, $to) {
            $query = Attendance::where('class_id', $class->id);
            if ($from) {
                $query->whereDate('date', '>=', $from);
            }
            if ($to) {
                $query->whereDate('date', '<=', $to);
            }

            $counts = (clone $query)
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');
            $byStatus = [
                'present' => (int) ($counts['present'] ?? 0),
                'absent' => (int) ($counts['absent'] ?? 0),
                'late' => (int) ($counts['late'] ?? 0),
                'excused' => (int) ($counts['excused'] ?? 0),
            ];
            $total = array_sum($byStatus);

            return [
                'class_id' => $class->id,
                'class_name' => trim($class->name . ' ' . ($class->section ?? '')),
                'students_count' => (int) $class->students_count,
                'from' => $from,
                'to' => $to,
                'total_marked' => $total,
                'counts' => $byStatus,
                // Late still counts as attended (same rule as parent view).
                'attendance_percentage' => $total > 0
                    ? round((($byStatus['present'] + $byStatus['late']) / $total) * 100, 1)
                    : null,
                'days_marked' => (int) (clone $query)
                    ->selectRaw('count(distinct date) as days')->value('days'),
            ];
        })->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    // ------------------------------------------------------------------
    // Results entry (always unpublished; admin publishes)
    // ------------------------------------------------------------------

    /**
     * GET teacher/results/options — the teacher's (class, subject)
     * assignments plus terms, for the entry-grid selectors.
     */
    public function resultsOptions(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $assignments = Subject::with('class')
            ->where('teacher_id', $teacher->id)
            ->whereNotNull('class_id')
            ->orderBy('name')
            ->get()
            ->map(fn (Subject $s) => [
                'subject_id' => $s->id,
                'subject_name' => $s->name,
                'subject_code' => $s->code,
                'class_id' => $s->class_id,
                'class_name' => $s->class
                    ? trim($s->class->name . ' ' . ($s->class->section ?? ''))
                    : null,
            ])
            ->values();

        $terms = Term::orderByDesc('is_current')->orderByDesc('start_date')->get()
            ->map(fn (Term $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'academic_session_id' => $t->academic_session_id,
                'start_date' => $t->start_date?->toDateString(),
                'end_date' => $t->end_date?->toDateString(),
                'is_current' => (bool) $t->is_current,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => ['assignments' => $assignments, 'terms' => $terms],
        ]);
    }

    /**
     * GET teacher/results/grid?class_id=&subject_id=&term_id=
     * Roster of the class with existing results for the subject+term.
     * Only for a subject this teacher teaches in that class.
     */
    public function resultsGrid(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $validated = $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'term_id' => 'required|integer|exists:terms,id',
        ]);

        $subject = $this->ownedSubject($teacher, (int) $validated['subject_id'], (int) $validated['class_id']);
        if (!$subject) {
            return $this->forbiddenSubject();
        }

        $students = Student::where('class_id', $validated['class_id'])
            ->where('status', 'active')
            ->orderBy('last_name')->orderBy('first_name')->get();

        $results = Result::where('subject_id', $subject->id)
            ->where('term_id', $validated['term_id'])
            ->whereIn('student_id', $students->pluck('id'))
            ->get()
            ->keyBy('student_id');

        $class = SchoolClass::find($validated['class_id']);
        $term = Term::find($validated['term_id']);

        return response()->json([
            'success' => true,
            'data' => [
                'class' => [
                    'id' => $class->id,
                    'name' => trim($class->name . ' ' . ($class->section ?? '')),
                ],
                'subject' => [
                    'id' => $subject->id,
                    'name' => $subject->name,
                    'code' => $subject->code,
                ],
                'term' => [
                    'id' => $term->id,
                    'name' => $term->name,
                    'is_current' => (bool) $term->is_current,
                ],
                'default_max_score' => (float) ($results->first()?->max_score ?? 100),
                'students' => $students->map(function (Student $s) use ($results) {
                    $result = $results->get($s->id);

                    return [
                        ...$this->presentStudent($s),
                        'result' => $result ? [
                            'id' => $result->id,
                            'score' => $result->score !== null ? (float) $result->score : null,
                            'max_score' => (float) ($result->max_score ?? 100),
                            'percentage' => $result->percentage(),
                            'grade' => $result->grade,
                            'remarks' => $result->remarks,
                            'published' => $result->published_at !== null,
                            'published_at' => $result->published_at?->toIso8601String(),
                        ] : null,
                    ];
                })->values(),
            ],
        ]);
    }

    /**
     * POST teacher/results/bulk
     * {class_id, subject_id, term_id, max_score?, entries[{student_id, score, remarks?}]}
     *
     * Rules: subject must be one this teacher teaches in this class;
     * every student must belong to the class; score within max; grade
     * computed server-side; rows are always unpublished; a batch that
     * touches an already-published result is rejected whole (422) —
     * an admin must unpublish before the teacher can correct it.
     */
    public function resultsBulkStore(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $validated = $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'term_id' => 'required|integer|exists:terms,id',
            'max_score' => 'nullable|numeric|gt:0|max:1000',
            'entries' => 'required|array|min:1',
            'entries.*.student_id' => 'required|integer|exists:students,id',
            'entries.*.score' => 'required|numeric|min:0',
            'entries.*.remarks' => 'nullable|string|max:1000',
        ]);

        $subject = $this->ownedSubject($teacher, (int) $validated['subject_id'], (int) $validated['class_id']);
        if (!$subject) {
            return $this->forbiddenSubject();
        }

        $maxScore = (float) ($validated['max_score'] ?? 100);
        foreach ($validated['entries'] as $i => $entry) {
            if ((float) $entry['score'] > $maxScore) {
                throw ValidationException::withMessages([
                    "entries.{$i}.score" => "Score must not exceed the maximum of {$maxScore}.",
                ]);
            }
        }

        $studentIds = collect($validated['entries'])->pluck('student_id')->unique();
        $inClass = Student::where('class_id', $validated['class_id'])
            ->whereIn('id', $studentIds)->pluck('id');
        if ($inClass->count() !== $studentIds->count()) {
            throw ValidationException::withMessages([
                'entries' => 'Every student must belong to the selected class.',
            ]);
        }

        $published = Result::where('subject_id', $subject->id)
            ->where('term_id', $validated['term_id'])
            ->whereIn('student_id', $studentIds)
            ->whereNotNull('published_at')
            ->exists();
        if ($published) {
            throw ValidationException::withMessages([
                'entries' => 'One or more of these results has already been published. '
                    . 'Ask an admin to unpublish it before making corrections.',
            ]);
        }

        $term = Term::find($validated['term_id']);

        $saved = DB::transaction(fn () => collect($validated['entries'])
            ->map(function (array $entry) use ($subject, $validated, $maxScore, $term) {
                $score = (float) $entry['score'];

                return Result::updateOrCreate(
                    [
                        'student_id' => $entry['student_id'],
                        'subject_id' => $subject->id,
                        'term_id' => $validated['term_id'],
                    ],
                    [
                        'score' => $score,
                        'max_score' => $maxScore,
                        'grade' => Result::gradeFor($score, $maxScore),
                        'remarks' => $entry['remarks'] ?? null,
                        'academic_session_id' => $term?->academic_session_id,
                        // Teacher entry never publishes (and never
                        // unpublishes: published rows were rejected above).
                        'published_at' => null,
                        'published_by' => null,
                    ]
                );
            }));

        return response()->json([
            'success' => true,
            'message' => 'Saved ' . $saved->count() . ' result(s) as unpublished. '
                . 'An admin will review and publish them.',
            'data' => $saved->map(fn (Result $r) => [
                'id' => $r->id,
                'student_id' => $r->student_id,
                'subject_id' => $r->subject_id,
                'term_id' => $r->term_id,
                'score' => (float) $r->score,
                'max_score' => (float) $r->max_score,
                'percentage' => $r->percentage(),
                'grade' => $r->grade,
                'remarks' => $r->remarks,
                'published' => false,
            ])->values(),
        ]);
    }

    // ------------------------------------------------------------------
    // Timetable + announcements
    // ------------------------------------------------------------------

    /** GET teacher/timetable — only entries where teacher_id = me, grouped by day. */
    public function timetable(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $entries = TimetableEntry::with(['schoolClass', 'subject'])
            ->where('teacher_id', $teacher->id)
            ->orderBy('day_of_week')->orderBy('start_time')
            ->get();

        $days = collect(range(1, 7))->map(fn (int $day) => [
            'day_of_week' => $day,
            'entries' => $entries->where('day_of_week', $day)
                ->map(fn (TimetableEntry $e) => $this->presentTimetableEntry($e))
                ->values(),
        ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'days' => $days,
                'entries' => $entries
                    ->map(fn (TimetableEntry $e) => $this->presentTimetableEntry($e))
                    ->values(),
            ],
        ]);
    }

    /**
     * GET teacher/announcements — published, in-date announcements for
     * everyone, for teachers, or for one of the teacher's classes.
     * Parent-only, draft, scheduled and expired items are excluded.
     */
    public function announcements(Request $request): JsonResponse
    {
        $teacher = $this->teacherProfile($request);
        if (!$teacher) {
            return $this->noTeacherProfile();
        }

        $classIds = $this->teacherClassIds($teacher);

        $items = Announcement::with(['publisher:id,name', 'schoolClass:id,name,section'])
            ->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($q) use ($classIds) {
                $q->whereIn('audience', ['all', 'teachers']);
                if ($classIds !== []) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('audience', 'class')
                        ->whereIn('class_id', $classIds));
                }
            })
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (Announcement $a) => [
                'id' => $a->id,
                'title' => $a->title,
                'content' => $a->content,
                'audience' => $a->audience,
                'class_id' => $a->class_id,
                'class_name' => $a->schoolClass
                    ? trim($a->schoolClass->name . ' ' . ($a->schoolClass->section ?? ''))
                    : null,
                'is_published' => (bool) $a->is_published,
                'is_pinned' => (bool) $a->is_pinned,
                'published_at' => $a->published_at?->toIso8601String(),
                'expires_at' => $a->expires_at?->toIso8601String(),
                'publisher_name' => $a->publisher?->name,
                'created_at' => $a->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json(['success' => true, 'data' => $items]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function teacherProfile(Request $request): ?Teacher
    {
        return Teacher::with('user')->where('user_id', $request->user()->id)->first();
    }

    /** @return int[] class ids the teacher is form/subject teacher for */
    private function teacherClassIds(Teacher $teacher): array
    {
        $formClasses = SchoolClass::where('teacher_id', $teacher->id)->pluck('id');
        $subjectClasses = Subject::where('teacher_id', $teacher->id)
            ->whereNotNull('class_id')->pluck('class_id');

        return $formClasses->merge($subjectClasses)->unique()->values()->all();
    }

    /** @return array<int, array> my-classes payload (form + subject classes) */
    private function myClasses(Teacher $teacher): array
    {
        $subjectsByClass = Subject::where('teacher_id', $teacher->id)
            ->whereNotNull('class_id')
            ->orderBy('name')->get()
            ->groupBy('class_id');

        return SchoolClass::whereIn('id', $this->teacherClassIds($teacher))
            ->withCount(['students' => fn ($q) => $q->where('status', 'active')])
            ->orderBy('name')->orderBy('section')->get()
            ->map(fn (SchoolClass $c) => [
                'id' => $c->id,
                'name' => trim($c->name . ' ' . ($c->section ?? '')),
                'section' => $c->section,
                'is_form_class' => (int) $c->teacher_id === (int) $teacher->id,
                'students_count' => (int) $c->students_count,
                'subjects' => ($subjectsByClass->get($c->id) ?? collect())
                    ->map(fn (Subject $s) => [
                        'id' => $s->id,
                        'name' => $s->name,
                        'code' => $s->code,
                    ])->values(),
            ])
            ->values()
            ->all();
    }

    /** Subject only when this teacher teaches it in this exact class. */
    private function ownedSubject(Teacher $teacher, int $subjectId, int $classId): ?Subject
    {
        return Subject::where('id', $subjectId)
            ->where('teacher_id', $teacher->id)
            ->where('class_id', $classId)
            ->first();
    }

    private function presentProfile(Teacher $teacher): array
    {
        return [
            'id' => $teacher->id,
            'user_id' => $teacher->user_id,
            'name' => $teacher->user?->name,
            'email' => $teacher->user?->email,
            'role' => $teacher->user?->role,
            'phone' => $teacher->phone,
            'qualification' => $teacher->qualification,
            'employment_date' => $teacher->employment_date?->toDateString(),
            'status' => $teacher->status,
        ];
    }

    /** Limited student shape: no parent contact, no fee/payment data. */
    private function presentStudent(Student $s): array
    {
        return [
            'id' => $s->id,
            'name' => trim($s->first_name . ' ' . $s->last_name),
            'first_name' => $s->first_name,
            'last_name' => $s->last_name,
            'admission_number' => $s->admission_number,
            'gender' => $s->gender,
            'photo_url' => $s->photo_url,
            'class_id' => $s->class_id,
            'status' => $s->status,
        ];
    }

    private function presentTimetableEntry(TimetableEntry $e): array
    {
        return [
            'id' => $e->id,
            'class_id' => $e->class_id,
            'class_name' => $e->schoolClass
                ? trim($e->schoolClass->name . ' ' . ($e->schoolClass->section ?? ''))
                : null,
            'subject_id' => $e->subject_id,
            'subject_name' => $e->subject?->name,
            'teacher_id' => $e->teacher_id,
            'day_of_week' => (int) $e->day_of_week,
            'start_time' => substr((string) $e->start_time, 0, 5),
            'end_time' => substr((string) $e->end_time, 0, 5),
            'room' => $e->room,
        ];
    }

    private function noTeacherProfile(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'No teacher profile is linked to your account. Please contact the school office.',
        ], 403);
    }

    private function forbiddenClass(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'You can only access classes you teach.',
        ], 403);
    }

    private function forbiddenSubject(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'You can only enter results for subjects you teach in that class.',
        ], 403);
    }
}

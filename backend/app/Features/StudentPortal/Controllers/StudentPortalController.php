<?php

namespace App\Features\StudentPortal\Controllers;

use App\Features\Assignments\Services\AssignmentSupport;
use App\Features\Documents\Services\StorageQuota;
use App\Features\Results\Services\ReportCardService;
use App\Features\Auth\Controllers\AuthController;
use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Assignment;
use App\Models\Attendance;
use App\Models\Document;
use App\Models\Result;
use App\Models\Student;
use App\Models\Submission;
use App\Models\TimetableEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student portal (role:student only, enforced in the route file).
 *
 * Scoping: everything derives from the Student record linked by
 * students.user_id; a student-role account with no linked record
 * gets 403 everywhere. A student only ever sees their own data —
 * there are deliberately no fees/payments endpoints here.
 *
 * Audience rules found in the schema:
 *  - Announcements: all|parents|teachers|class (no 'students'
 *    value), so students see 'all' plus their own class.
 *  - Documents: linked by student_id/application_id with
 *    access_level private|parents (no class link), so students see
 *    documents linked to themselves or uploaded by their account.
 */
class StudentPortalController extends Controller
{
    // ------------------------------------------------------------------
    // Profile
    // ------------------------------------------------------------------

    /** GET student/me */
    public function me(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        return response()->json(['success' => true, 'data' => $this->presentProfile($request, $student)]);
    }

    /** PATCH student/profile — display name only. */
    public function updateProfile(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validate(['name' => 'required|string|max:255']);
        $request->user()->update(['name' => $validated['name']]);

        return response()->json([
            'success' => true,
            'message' => 'Profile updated.',
            'data' => $this->presentProfile($request, $student->fresh()->load('class')),
        ]);
    }

    /** POST student/password/change — shared auth implementation. */
    public function changePassword(Request $request): JsonResponse
    {
        [, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        return app(AuthController::class)->changePassword($request);
    }

    // ------------------------------------------------------------------
    // Dashboard + academics
    // ------------------------------------------------------------------

    /** GET student/dashboard */
    public function dashboard(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $dayOfWeek = (int) now()->isoWeekday();
        $todayTimetable = $student->class_id
            ? TimetableEntry::with(['schoolClass', 'subject', 'teacher.user'])
                ->where('class_id', $student->class_id)
                ->where('day_of_week', $dayOfWeek)
                ->orderBy('start_time')->get()
                ->map(fn (TimetableEntry $e) => $this->presentTimetableEntry($e))->values()
            : collect();

        $recentResults = Result::with(['subject', 'term'])
            ->where('student_id', $student->id)->published()
            ->orderByDesc('published_at')->limit(5)->get()
            ->map(fn (Result $r) => PeoplePresenter::result($r))->values();

        $assignmentsEnabled = AssignmentSupport::enabled();
        $dueSoon = collect();
        if ($assignmentsEnabled && $student->class_id) {
            $assignments = Assignment::with(['schoolClass', 'subject', 'teacher.user'])
                ->published()->where('class_id', $student->class_id)
                ->where('due_at', '>=', now())
                ->orderBy('due_at')->limit(5)->get();
            $mine = $this->mySubmissions($student, $assignments->pluck('id'));
            $dueSoon = $assignments
                ->map(fn (Assignment $a) => AssignmentSupport::presentAssignment($a, $mine->get($a->id)))
                ->values();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => $this->presentProfile($request, $student),
                'class' => $student->class ? [
                    'id' => $student->class->id,
                    'name' => trim($student->class->name . ' ' . ($student->class->section ?? '')),
                    'section' => $student->class->section,
                ] : null,
                'today' => [
                    'date' => now()->toDateString(),
                    'day_of_week' => $dayOfWeek,
                    'timetable' => $todayTimetable,
                ],
                'attendance_summary' => $this->attendanceSummary($student),
                'recent_results' => $recentResults,
                'assignments_enabled' => $assignmentsEnabled,
                'assignments_due_soon' => $dueSoon,
                'announcements' => $this->announcementFeed($student, 5),
            ],
        ]);
    }

    /** GET student/timetable — own class, grouped by day. */
    public function timetable(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $entries = $student->class_id
            ? TimetableEntry::with(['schoolClass', 'subject', 'teacher.user'])
                ->where('class_id', $student->class_id)
                ->orderBy('day_of_week')->orderBy('start_time')->get()
            : collect();

        $days = collect(range(1, 7))->map(fn (int $day) => [
            'day_of_week' => $day,
            'entries' => $entries->where('day_of_week', $day)
                ->map(fn (TimetableEntry $e) => $this->presentTimetableEntry($e))->values(),
        ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'class_id' => $student->class_id,
                'days' => $days,
                'entries' => $entries
                    ->map(fn (TimetableEntry $e) => $this->presentTimetableEntry($e))->values(),
            ],
        ]);
    }

    /** GET student/attendance (?from=&to=) — own records only. */
    public function attendance(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        $records = Attendance::where('student_id', $student->id)
            ->when($validated['from'] ?? null, fn ($q, $v) => $q->whereDate('date', '>=', $v))
            ->when($validated['to'] ?? null, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->orderByDesc('date')->limit(200)->get()
            ->map(fn (Attendance $a) => PeoplePresenter::attendance($a))->values();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $this->attendanceSummary(
                    $student,
                    $validated['from'] ?? null,
                    $validated['to'] ?? null
                ),
                'records' => $records,
            ],
        ]);
    }

    /** GET student/results (?term_id=) — published only. */
    public function results(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validate(['term_id' => 'nullable|integer']);

        $results = Result::with(['subject', 'term'])
            ->where('student_id', $student->id)->published()
            ->when($validated['term_id'] ?? null, fn ($q, $v) => $q->where('term_id', $v))
            ->orderByDesc('term_id')->get();

        $percentages = $results->map(fn (Result $r) => $r->percentage())
            ->filter(fn ($p) => $p !== null);

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'published_results' => $results->count(),
                    'average_percentage' => $percentages->isNotEmpty()
                        ? round($percentages->avg(), 1) : null,
                ],
                'results' => $results
                    ->map(fn (Result $r) => PeoplePresenter::result($r))->values(),
            ],
        ]);
    }

    /** GET student/report-card (?term_id=&session_id=) — own published results. */
    public function reportCard(Request $request, ReportCardService $reportCards): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $validated = $request->validate([
            'term_id' => 'nullable|integer|exists:terms,id',
            'session_id' => 'nullable|integer|exists:academic_sessions,id',
        ]);

        return response()->json([
            'success' => true,
            'data' => $reportCards->build(
                $student,
                isset($validated['term_id']) ? (int) $validated['term_id'] : null,
                isset($validated['session_id']) ? (int) $validated['session_id'] : null,
            ),
        ]);
    }

    /** GET student/announcements — 'all' + own class, published/in-date. */
    public function announcements(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        return response()->json([
            'success' => true,
            'data' => $this->announcementFeed($student, 100),
        ]);
    }

    // ------------------------------------------------------------------
    // Documents
    // ------------------------------------------------------------------

    /** GET student/documents — own linked documents only. */
    public function documents(Request $request): JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $items = Document::where(fn ($q) => $q
                ->where('student_id', $student->id)
                ->orWhere('uploaded_by', $request->user()->id))
            ->orderByDesc('uploaded_at')->latest()
            ->limit(100)->get()
            ->map(fn (Document $d) => $this->presentDocument($d))->values();

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** GET student/documents/{id}/download — own only, else 404. */
    public function documentDownload(Request $request, int $id): StreamedResponse|JsonResponse
    {
        [$student, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $document = Document::where('id', $id)
            ->where(fn ($q) => $q
                ->where('student_id', $student->id)
                ->orWhere('uploaded_by', $request->user()->id))
            ->first();
        if (!$document) {
            return response()->json([
                'success' => false,
                'message' => 'Document not found.',
            ], 404);
        }

        return AssignmentSupport::streamFile($document->file_path, $document->file_name);
    }

    // ------------------------------------------------------------------
    // Assignments
    // ------------------------------------------------------------------

    /** GET student/assignments — own class, published, with my status. */
    public function assignments(Request $request): JsonResponse
    {
        [$student, $error] = $this->guardAssignments($request);
        if ($error) {
            return $error;
        }

        $assignments = $student->class_id
            ? Assignment::with(['schoolClass', 'subject', 'teacher.user'])
                ->published()->where('class_id', $student->class_id)
                ->orderByDesc('due_at')->latest()->limit(200)->get()
            : collect();
        $mine = $this->mySubmissions($student, $assignments->pluck('id'));

        return response()->json([
            'success' => true,
            'data' => $assignments
                ->map(fn (Assignment $a) => AssignmentSupport::presentAssignment($a, $mine->get($a->id)))
                ->values(),
        ]);
    }

    /** GET student/assignments/{id} — own class published only. */
    public function assignmentShow(Request $request, int $id): JsonResponse
    {
        [$student, $error] = $this->guardAssignments($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->visibleAssignment($student, $id);
        if (!$assignment) {
            return $this->assignmentNotFound();
        }

        $mine = Submission::where('assignment_id', $assignment->id)
            ->where('student_id', $student->id)->first();

        return response()->json([
            'success' => true,
            'data' => AssignmentSupport::presentAssignment($assignment, $mine),
        ]);
    }

    /**
     * POST student/assignments/{id}/submit — content and/or file.
     * Resubmission replaces what is sent and is allowed until the
     * submission is graded (then 422). Late submissions are accepted
     * and flagged is_late.
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        [$student, $error] = $this->guardAssignments($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->visibleAssignment($student, $id);
        if (!$assignment) {
            return $this->assignmentNotFound();
        }

        $validated = $request->validate([
            'content' => 'nullable|string|max:10000',
            'file' => AssignmentSupport::fileRules(),
        ]);

        try {
            [$existing, $submission] = \Illuminate\Support\Facades\DB::transaction(
                function () use ($request, $assignment, $student, $validated) {
            $existing = Submission::where('assignment_id', $assignment->id)
                ->where('student_id', $student->id)->lockForUpdate()->first();

            if ($existing?->isGraded()) {
                throw new \DomainException('graded');
            }

            $content = $request->has('content')
                ? (trim((string) ($validated['content'] ?? '')) ?: null)
                : $existing?->content;
            $hasNewFile = $request->hasFile('file');

            if ($content === null && !$hasNewFile && !$existing?->file_path) {
                throw ValidationException::withMessages([
                    'content' => 'Write your answer or attach a file.',
                ]);
            }

            if ($hasNewFile) {
                StorageQuota::assertCanStore($request->user()->id, (int) $request->file('file')->getSize());
            }
            $oldFile = $existing?->file_path;
            $stored = $hasNewFile
                ? AssignmentSupport::storeFile($request->file('file'), 'assignments/submissions')
                : null;

            $now = now();
            $submission = Submission::updateOrCreate(
                ['assignment_id' => $assignment->id, 'student_id' => $student->id],
                [
                    'content' => $content,
                    'file_path' => $stored['path'] ?? $existing?->file_path,
                    'file_name' => $stored['name'] ?? $existing?->file_name,
                    'file_size' => $stored['size'] ?? $existing?->file_size,
                    'submitted_at' => $now,
                    'is_late' => $assignment->due_at !== null && $now->gt($assignment->due_at),
                ]
            );

            if ($stored && $oldFile && $oldFile !== $stored['path']) {
                AssignmentSupport::deleteFile($oldFile);
            }
                    return [$existing, $submission];
                }
            );
        } catch (\DomainException) {
            return response()->json([
                'success' => false,
                'message' => 'This submission has been graded and can no longer be changed.',
            ], 422);
        }
        return response()->json([
            'success' => true,
            'message' => $existing ? 'Submission updated.' : 'Assignment submitted.',
            'data' => AssignmentSupport::presentSubmission($submission->fresh()),
        ], $existing ? 200 : 201);
    }

    /** GET student/assignments/{id}/attachment — own class published. */
    public function assignmentAttachment(Request $request, int $id): StreamedResponse|JsonResponse
    {
        [$student, $error] = $this->guardAssignments($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->visibleAssignment($student, $id);
        if (!$assignment) {
            return $this->assignmentNotFound();
        }

        return AssignmentSupport::streamFile($assignment->attachment_path, $assignment->attachment_name);
    }

    /** GET student/assignments/{id}/submission/file — my file only. */
    public function submissionFile(Request $request, int $id): StreamedResponse|JsonResponse
    {
        [$student, $error] = $this->guardAssignments($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->visibleAssignment($student, $id);
        if (!$assignment) {
            return $this->assignmentNotFound();
        }

        $submission = Submission::where('assignment_id', $assignment->id)
            ->where('student_id', $student->id)->first();
        if (!$submission) {
            return response()->json([
                'success' => false,
                'message' => 'Submission not found.',
            ], 404);
        }

        return AssignmentSupport::streamFile($submission->file_path, $submission->file_name);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array{0: ?Student, 1: ?JsonResponse} */
    private function guard(Request $request): array
    {
        $student = Student::with('class')
            ->where('user_id', $request->user()->id)->first();
        if (!$student) {
            return [null, response()->json([
                'success' => false,
                'message' => 'No student profile is linked to your account yet. '
                    . 'Student logins are linked by the school office — please contact them to link your account.',
                'code' => 'STUDENT_NOT_LINKED',
            ], 403)];
        }
        if (in_array($student->status, ['withdrawn', 'graduated', 'inactive', 'suspended'], true)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Your student record is ' . $student->status
                    . ', so portal access is closed. Please contact the school office if this is a mistake.',
                'code' => 'STUDENT_INACTIVE',
            ], 403)];
        }

        return [$student, null];
    }

    /** @return array{0: ?Student, 1: ?JsonResponse} */
    private function guardAssignments(Request $request): array
    {
        if (!AssignmentSupport::enabled()) {
            return [null, AssignmentSupport::disabledResponse()];
        }

        return $this->guard($request);
    }

    private function visibleAssignment(Student $student, int $id): ?Assignment
    {
        if (!$student->class_id) {
            return null;
        }

        return Assignment::with(['schoolClass', 'subject', 'teacher.user'])
            ->published()
            ->where('class_id', $student->class_id)
            ->find($id);
    }

    /** @return \Illuminate\Support\Collection<int, Submission> keyed by assignment_id */
    private function mySubmissions(Student $student, $assignmentIds)
    {
        if (collect($assignmentIds)->isEmpty()) {
            return collect();
        }

        return Submission::where('student_id', $student->id)
            ->whereIn('assignment_id', $assignmentIds)
            ->get()->keyBy('assignment_id');
    }

    /** @return array<string, mixed> */
    private function presentProfile(Request $request, Student $student): array
    {
        return [
            'id' => $student->id,
            'user_id' => $student->user_id,
            'name' => $request->user()->name,
            'email' => $request->user()->email,
            'role' => $request->user()->role,
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'admission_number' => $student->admission_number,
            'gender' => $student->gender,
            'photo_url' => $student->photo_url,
            'status' => $student->status,
            'class_id' => $student->class_id,
            'class_name' => $student->class
                ? trim($student->class->name . ' ' . ($student->class->section ?? ''))
                : null,
            'assignments_enabled' => AssignmentSupport::enabled(),
        ];
    }

    /** @return array<string, mixed> */
    private function attendanceSummary(Student $student, ?string $from = null, ?string $to = null): array
    {
        $counts = Attendance::where('student_id', $student->id)
            ->when($from, fn ($q, $v) => $q->whereDate('date', '>=', $v))
            ->when($to, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status');

        $byStatus = [
            'present' => (int) ($counts['present'] ?? 0),
            'absent' => (int) ($counts['absent'] ?? 0),
            'late' => (int) ($counts['late'] ?? 0),
            'excused' => (int) ($counts['excused'] ?? 0),
        ];
        $total = array_sum($byStatus);

        return [
            'total_marked' => $total,
            'counts' => $byStatus,
            // Late still counts as attended (parent/teacher rule).
            'attendance_percentage' => $total > 0
                ? round((($byStatus['present'] + $byStatus['late']) / $total) * 100, 1)
                : null,
        ];
    }

    /** @return \Illuminate\Support\Collection<int, array> */
    private function announcementFeed(Student $student, int $limit)
    {
        return Announcement::with(['publisher:id,name', 'schoolClass:id,name,section'])
            ->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($q) use ($student) {
                $q->where('audience', 'all');
                if ($student->class_id) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('audience', 'class')
                        ->where('class_id', $student->class_id));
                }
            })
            ->orderByDesc('is_pinned')->orderByDesc('published_at')->latest()
            ->limit($limit)->get()
            ->map(fn (Announcement $a) => [
                'id' => $a->id,
                'title' => $a->title,
                'content' => $a->content,
                'audience' => $a->audience,
                'class_id' => $a->class_id,
                'class_name' => $a->schoolClass
                    ? trim($a->schoolClass->name . ' ' . ($a->schoolClass->section ?? ''))
                    : null,
                'is_pinned' => (bool) $a->is_pinned,
                'published_at' => $a->published_at?->toIso8601String(),
                'expires_at' => $a->expires_at?->toIso8601String(),
                'publisher_name' => $a->publisher?->name,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->values();
    }

    /** @return array<string, mixed> */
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
            'teacher_name' => $e->teacher?->user?->name,
            'day_of_week' => (int) $e->day_of_week,
            'start_time' => substr((string) $e->start_time, 0, 5),
            'end_time' => substr((string) $e->end_time, 0, 5),
            'room' => $e->room,
        ];
    }

    /** @return array<string, mixed> */
    private function presentDocument(Document $d): array
    {
        return [
            'id' => $d->id,
            'source' => 'document',
            'title' => $d->title,
            'file_name' => $d->file_name,
            'file_size' => $d->file_size,
            'mime_type' => $d->mime_type,
            'category' => $d->category,
            'student_id' => $d->student_id,
            'uploaded_at' => $d->uploaded_at?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }

    private function assignmentNotFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Assignment not found.',
        ], 404);
    }
}

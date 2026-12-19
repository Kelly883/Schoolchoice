<?php

namespace App\Features\Assignments\Controllers;

use App\Features\Assignments\Services\AssignmentSupport;
use App\Features\Documents\Services\StorageQuota;
use App\Features\Notifications\Services\NotificationService;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Submission;
use App\Models\Teacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Teacher assignments (role:teacher). A teacher only ever sees and
 * manages assignments they created, for classes they teach (form
 * class or a class where they teach a subject — the teacher-portal
 * derivation). A subject, when given, must be one they teach in
 * that exact class. Foreign assignment/submission ids are 404.
 */
class TeacherAssignmentController extends Controller
{
    /** GET teacher/assignments (?class_id=&status=) — own only. */
    public function index(Request $request): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'class_id' => 'nullable|integer',
            'status' => ['nullable', Rule::in(Assignment::STATUSES)],
        ]);

        $items = Assignment::with(['schoolClass', 'subject', 'teacher.user'])
            ->withCount([
                'submissions',
                'submissions as graded_count' => fn ($q) => $q->whereNotNull('graded_at'),
            ])
            ->where('teacher_id', $teacher->id)
            ->when($validated['class_id'] ?? null, fn ($q, $v) => $q->where('class_id', $v))
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('due_at')->latest()
            ->limit(200)->get()
            ->map(fn (Assignment $a) => AssignmentSupport::presentAssignment($a))
            ->values();

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** POST teacher/assignments — own class only; draft by default. */
    public function store(Request $request): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $validated = $this->validateAssignment($request, creating: true);
        if ($response = $this->checkClassSubject($teacher, $validated)) {
            return $response;
        }

        if ($request->hasFile('attachment')) {
            StorageQuota::assertCanStore($request->user()->id, (int) $request->file('attachment')->getSize());
        }
        $attachment = $request->hasFile('attachment')
            ? AssignmentSupport::storeFile($request->file('attachment'), 'assignments/attachments')
            : null;

        $published = ($validated['status'] ?? 'draft') === 'published';
        $assignment = Assignment::create([
            'class_id' => $validated['class_id'],
            'subject_id' => $validated['subject_id'] ?? null,
            'teacher_id' => $teacher->id,
            'title' => $validated['title'],
            'instructions' => $validated['instructions'] ?? null,
            'due_at' => $validated['due_at'],
            'max_score' => $validated['max_score'] ?? 100,
            'attachment_path' => $attachment['path'] ?? null,
            'attachment_name' => $attachment['name'] ?? null,
            'attachment_size' => $attachment['size'] ?? null,
            'status' => $published ? 'published' : 'draft',
            'published_at' => $published ? now() : null,
        ]);

        if ($published) {
            AssignmentSupport::audit($request, 'assignment.published', Assignment::class, $assignment->id, null, [
                'title' => $assignment->title,
                'class_id' => $assignment->class_id,
            ]);
            app(NotificationService::class)->assignmentPublished($assignment);
        }

        return response()->json([
            'success' => true,
            'message' => $published ? 'Assignment published.' : 'Assignment saved as draft.',
            'data' => AssignmentSupport::presentAssignment(
                $assignment->load(['schoolClass', 'subject', 'teacher.user'])
            ),
        ], 201);
    }

    /** GET teacher/assignments/{id} — own only, with summary counts. */
    public function show(Request $request, int $id): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->ownAssignment($teacher, $id);
        if (!$assignment) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => AssignmentSupport::presentAssignment($assignment, null, true),
        ]);
    }

    /**
     * PATCH (or POST, for multipart forms) teacher/assignments/{id}.
     * Draft or published may be edited; the class can only move to
     * another own class, and a subject must still be theirs there.
     * Lowering max_score below an existing grade is rejected.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->ownAssignment($teacher, $id);
        if (!$assignment) {
            return $this->notFound();
        }

        $validated = $this->validateAssignment($request, creating: false);

        $merged = [
            'class_id' => $validated['class_id'] ?? $assignment->class_id,
            'subject_id' => array_key_exists('subject_id', $validated)
                ? $validated['subject_id'] : $assignment->subject_id,
        ];
        if ($response = $this->checkClassSubject($teacher, $merged)) {
            return $response;
        }

        if (isset($validated['max_score'])) {
            $highest = $assignment->submissions()->max('score');
            if ($highest !== null && (float) $validated['max_score'] < (float) $highest) {
                throw ValidationException::withMessages([
                    'max_score' => 'Maximum score cannot be below an existing grade of '
                        . rtrim(rtrim(number_format((float) $highest, 2, '.', ''), '0'), '.') . '.',
                ]);
            }
        }

        $oldAttachment = $assignment->attachment_path;
        $updates = collect($validated)
            ->only(['class_id', 'subject_id', 'title', 'instructions', 'due_at', 'max_score'])
            ->all();

        if ($request->hasFile('attachment')) {
            StorageQuota::assertCanStore($request->user()->id, (int) $request->file('attachment')->getSize());
            $stored = AssignmentSupport::storeFile($request->file('attachment'), 'assignments/attachments');
            $updates['attachment_path'] = $stored['path'];
            $updates['attachment_name'] = $stored['name'];
            $updates['attachment_size'] = $stored['size'];
        } elseif ($request->boolean('remove_attachment')) {
            $updates['attachment_path'] = null;
            $updates['attachment_name'] = null;
            $updates['attachment_size'] = null;
        }

        $assignment->update($updates);
        if (array_key_exists('attachment_path', $updates) && $oldAttachment) {
            AssignmentSupport::deleteFile($oldAttachment);
        }

        return response()->json([
            'success' => true,
            'message' => 'Assignment updated.',
            'data' => AssignmentSupport::presentAssignment(
                $assignment->fresh()->load(['schoolClass', 'subject', 'teacher.user']), null, true
            ),
        ]);
    }

    /** DELETE teacher/assignments/{id} — own drafts only. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->ownAssignment($teacher, $id);
        if (!$assignment) {
            return $this->notFound();
        }
        if ($assignment->isPublished()) {
            return response()->json([
                'success' => false,
                'message' => 'Only draft assignments can be deleted.',
            ], 422);
        }

        AssignmentSupport::deleteFile($assignment->attachment_path);
        $assignment->delete();

        return response()->json(['success' => true, 'message' => 'Assignment deleted.']);
    }

    /** POST teacher/assignments/{id}/publish — notifies class + parents. */
    public function publish(Request $request, int $id): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->ownAssignment($teacher, $id);
        if (!$assignment) {
            return $this->notFound();
        }

        if (!$assignment->isPublished()) {
            $assignment->update(['status' => 'published', 'published_at' => now()]);
            AssignmentSupport::audit($request, 'assignment.published', Assignment::class, $assignment->id, null, [
                'title' => $assignment->title,
                'class_id' => $assignment->class_id,
            ]);
            // Outside any transaction: dedupe unique-violation safety.
            app(NotificationService::class)->assignmentPublished($assignment->fresh());
        }

        return response()->json([
            'success' => true,
            'message' => 'Assignment published.',
            'data' => AssignmentSupport::presentAssignment(
                $assignment->fresh()->load(['schoolClass', 'subject', 'teacher.user']), null, true
            ),
        ]);
    }

    /**
     * GET teacher/assignments/{id}/submissions — roster view: every
     * active student in the class with their submission or null,
     * plus submitted/graded/missing/average summary.
     */
    public function submissions(Request $request, int $id): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->ownAssignment($teacher, $id);
        if (!$assignment) {
            return $this->notFound();
        }

        $submissions = $assignment->submissions()->with('student')->get()->keyBy('student_id');
        $students = Student::where('class_id', $assignment->class_id)
            ->where('status', 'active')
            ->orderBy('last_name')->orderBy('first_name')->get();

        // Submitters no longer on the active roster stay visible.
        $extraIds = $submissions->keys()->diff($students->pluck('id'));
        if ($extraIds->isNotEmpty()) {
            $students = $students->concat(
                Student::whereIn('id', $extraIds)->orderBy('last_name')->get()
            );
        }

        return response()->json([
            'success' => true,
            'data' => [
                'assignment' => AssignmentSupport::presentAssignment($assignment),
                'summary' => AssignmentSupport::summary($assignment),
                'students' => $students->map(function (Student $s) use ($submissions) {
                    $submission = $submissions->get($s->id);

                    return [
                        'student' => [
                            'id' => $s->id,
                            'name' => trim($s->first_name . ' ' . $s->last_name),
                            'admission_number' => $s->admission_number,
                            'class_id' => $s->class_id,
                            'status' => $s->status,
                        ],
                        'submission' => $submission
                            ? AssignmentSupport::presentSubmission($submission)
                            : null,
                        'submission_status' => $submission === null
                            ? 'missing'
                            : ($submission->isGraded() ? 'graded' : 'submitted'),
                    ];
                })->values(),
                'submissions' => $submissions->values()
                    ->map(fn (Submission $s) => AssignmentSupport::presentSubmission($s, true))
                    ->values(),
            ],
        ]);
    }

    /** POST teacher/submissions/{id}/grade — own assignments only. */
    public function grade(Request $request, int $id): JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $submission = Submission::with(['assignment', 'student'])
            ->whereHas('assignment', fn ($q) => $q->where('teacher_id', $teacher->id))
            ->find($id);
        if (!$submission) {
            return response()->json([
                'success' => false,
                'message' => 'Submission not found.',
            ], 404);
        }

        $validated = $request->validate([
            'score' => 'required|numeric|min:0',
            'feedback' => 'nullable|string|max:5000',
        ]);

        $max = (float) $submission->assignment->max_score;
        if ((float) $validated['score'] > $max) {
            throw ValidationException::withMessages([
                'score' => 'Score must be between 0 and '
                    . rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.') . '.',
            ]);
        }

        // Lock the submission row so a concurrent student resubmit
        // (which locks the same row) cannot interleave with grading:
        // whichever transaction wins, the other sees its result —
        // a resubmit after grading is refused, a grade after a
        // resubmit grades the new work.
        [$submission, $old] = \Illuminate\Support\Facades\DB::transaction(function () use ($submission, $validated, $request) {
            $locked = Submission::whereKey($submission->id)->lockForUpdate()->first() ?? $submission;
            $old = [
                'score' => $locked->score !== null ? (float) $locked->score : null,
                'feedback' => $locked->feedback,
                'graded_at' => $locked->graded_at?->toIso8601String(),
            ];
            $locked->update([
                'score' => $validated['score'],
                'feedback' => $validated['feedback'] ?? null,
                'graded_by' => $request->user()->id,
                'graded_at' => now(),
            ]);

            return [$locked, $old];
        });

        AssignmentSupport::audit($request, 'submission.graded', Submission::class, $submission->id, $old, [
            'score' => (float) $submission->score,
            'feedback' => $submission->feedback,
            'assignment_id' => $submission->assignment_id,
            'student_id' => $submission->student_id,
        ]);
        app(NotificationService::class)->submissionGraded($submission->fresh());

        return response()->json([
            'success' => true,
            'message' => 'Submission graded.',
            'data' => AssignmentSupport::presentSubmission(
                $submission->fresh()->load('student'), true
            ),
        ]);
    }

    /** GET teacher/assignments/{id}/attachment — own only. */
    public function attachment(Request $request, int $id): StreamedResponse|JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }
        $assignment = $this->ownAssignment($teacher, $id);
        if (!$assignment) {
            return $this->notFound();
        }

        return AssignmentSupport::streamFile($assignment->attachment_path, $assignment->attachment_name);
    }

    /** GET teacher/submissions/{id}/file — own assignments only. */
    public function submissionFile(Request $request, int $id): StreamedResponse|JsonResponse
    {
        [$teacher, $error] = $this->guard($request);
        if ($error) {
            return $error;
        }

        $submission = Submission::whereHas(
            'assignment',
            fn ($q) => $q->where('teacher_id', $teacher->id)
        )->find($id);
        if (!$submission) {
            return response()->json([
                'success' => false,
                'message' => 'Submission not found.',
            ], 404);
        }

        return AssignmentSupport::streamFile($submission->file_path, $submission->file_name);
    }

    // ------------------------------------------------------------------

    /** @return array{0: ?Teacher, 1: ?JsonResponse} */
    private function guard(Request $request): array
    {
        if (!AssignmentSupport::enabled()) {
            return [null, AssignmentSupport::disabledResponse()];
        }
        $teacher = Teacher::with('user')->where('user_id', $request->user()->id)->first();
        if (!$teacher) {
            return [null, response()->json([
                'success' => false,
                'message' => 'No teacher profile is linked to your account. Please contact the school office.',
            ], 403)];
        }

        return [$teacher, null];
    }

    private function ownAssignment(Teacher $teacher, int $id): ?Assignment
    {
        return Assignment::with(['schoolClass', 'subject', 'teacher.user'])
            ->where('teacher_id', $teacher->id)->find($id);
    }

    /** @return array<string, mixed> */
    private function validateAssignment(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'class_id' => $required . '|integer|exists:classes,id',
            'subject_id' => 'nullable|integer|exists:subjects,id',
            'title' => $required . '|string|max:255',
            'instructions' => 'nullable|string|max:10000',
            'due_at' => $required . '|date',
            'max_score' => 'nullable|numeric|gt:0|max:1000',
            'status' => ['nullable', Rule::in(Assignment::STATUSES)],
            'attachment' => AssignmentSupport::fileRules(),
            'remove_attachment' => 'nullable|boolean',
        ]);
    }

    /** Class must be the teacher's; subject must be theirs in it. */
    private function checkClassSubject(Teacher $teacher, array $values): ?JsonResponse
    {
        if (!in_array((int) $values['class_id'], AssignmentSupport::teacherClassIds($teacher), true)) {
            return response()->json([
                'success' => false,
                'message' => 'You can only set assignments for classes you teach.',
            ], 403);
        }

        if (!empty($values['subject_id'])) {
            $owned = Subject::where('id', $values['subject_id'])
                ->where('teacher_id', $teacher->id)
                ->where('class_id', $values['class_id'])
                ->exists();
            if (!$owned) {
                return response()->json([
                    'success' => false,
                    'message' => 'You can only set assignments for subjects you teach in that class.',
                ], 403);
            }
        }

        return null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Assignment not found.',
        ], 404);
    }
}

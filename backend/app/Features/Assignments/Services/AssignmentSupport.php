<?php

namespace App\Features\Assignments\Services;

use App\Features\Documents\Services\PrivateDocumentStorage;
use App\Models\Assignment;
use App\Models\AuditLog;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\Submission;
use App\Models\Subject;
use App\Models\Teacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared rules for assignments across teacher/student/parent/admin:
 * the school toggle, private-file handling, presenters, summary
 * counts and audit writes. Ownership/scoping stays in controllers.
 */
class AssignmentSupport
{
    public const DISABLED_MESSAGE = 'Assignments are currently disabled.';

    /** 10 MB, matching private documents. */
    public const MAX_KILOBYTES = 10240;

    private const EXTENSIONS = ['pdf', 'doc', 'docx', 'txt', 'png', 'jpg', 'jpeg'];

    private const MIMES = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt' => 'text/plain',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ];

    public static function enabled(): bool
    {
        // Column defaults true; a settings row predating the column
        // value (null) also means enabled.
        return SchoolSetting::current()->assignments_enabled !== false;
    }

    public static function disabledResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => self::DISABLED_MESSAGE,
            'code' => 'ASSIGNMENTS_DISABLED',
        ], 403);
    }

    /** @return array<int, string> */
    public static function fileRules(bool $required = false): array
    {
        return [
            $required ? 'required' : 'nullable',
            'file',
            'max:' . self::MAX_KILOBYTES,
            'mimes:' . implode(',', self::EXTENSIONS),
            'mimetypes:' . implode(',', array_unique(array_values(self::MIMES))),
        ];
    }

    /**
     * Store on the private disk under a random name; the original
     * name is metadata only (same rule as PrivateDocumentStorage,
     * whose extension allow-list does not include txt).
     *
     * @return array{path: string, name: string, size: int}
     */
    public static function storeFile(UploadedFile $file, string $directory): array
    {
        $extension = strtolower((string) ($file->extension() ?: $file->getClientOriginalExtension()));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            $extension = 'bin';
        }

        $path = $file->storeAs(
            trim($directory, '/'),
            Str::uuid()->toString() . '.' . $extension,
            PrivateDocumentStorage::DISK,
        );

        return [
            'path' => $path,
            'name' => PrivateDocumentStorage::safeOriginalName($file->getClientOriginalName()),
            'size' => (int) $file->getSize(),
        ];
    }

    public static function deleteFile(?string $path): void
    {
        if ($path) {
            Storage::disk(PrivateDocumentStorage::DISK)->delete($path);
        }
    }

    public static function streamFile(?string $path, ?string $name): StreamedResponse|JsonResponse
    {
        $disk = Storage::disk(PrivateDocumentStorage::DISK);
        if (!$path || !$disk->exists($path)) {
            return response()->json([
                'success' => false,
                'message' => 'File not found.',
            ], 404);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return response()->streamDownload(function () use ($disk, $path) {
            $stream = $disk->readStream($path);
            if ($stream) {
                fpassthru($stream);
                fclose($stream);
            }
        }, PrivateDocumentStorage::safeOriginalName($name), [
            'Content-Type' => self::MIMES[$extension] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return int[] form + subject class ids (teacher portal rule) */
    public static function teacherClassIds(Teacher $teacher): array
    {
        $form = SchoolClass::where('teacher_id', $teacher->id)->pluck('id');
        $subject = Subject::where('teacher_id', $teacher->id)
            ->whereNotNull('class_id')->pluck('class_id');

        return $form->merge($subject)->unique()->values()->all();
    }

    /**
     * Counts against the class's active roster. `missing` never goes
     * negative if a submitter has since left the class/roster.
     *
     * @return array<string, mixed>
     */
    public static function summary(Assignment $assignment): array
    {
        $students = Student::where('class_id', $assignment->class_id)
            ->where('status', 'active')->count();
        $submitted = $assignment->submissions()->count();
        $graded = $assignment->submissions()->whereNotNull('graded_at')->count();
        $average = $assignment->submissions()->whereNotNull('score')->avg('score');

        return [
            'students_count' => $students,
            'submitted_count' => $submitted,
            'graded_count' => $graded,
            'missing_count' => max(0, $students - $submitted),
            'late_count' => $assignment->submissions()->where('is_late', true)->count(),
            'average_score' => $average !== null ? round((float) $average, 2) : null,
        ];
    }

    /**
     * @param  Submission|null  $mySubmission  the viewer's (or child's)
     *                                         submission, when relevant
     * @return array<string, mixed>
     */
    public static function presentAssignment(
        Assignment $a,
        ?Submission $mySubmission = null,
        bool $withSummary = false,
    ): array {
        $data = [
            'id' => $a->id,
            'class_id' => $a->class_id,
            'class_name' => $a->schoolClass
                ? trim($a->schoolClass->name . ' ' . ($a->schoolClass->section ?? ''))
                : null,
            'subject_id' => $a->subject_id,
            'subject_name' => $a->subject?->name,
            'teacher_id' => $a->teacher_id,
            'teacher_name' => $a->teacher?->user?->name,
            'title' => $a->title,
            'instructions' => $a->instructions,
            'due_at' => $a->due_at?->toIso8601String(),
            'max_score' => (float) $a->max_score,
            'status' => $a->status,
            'published_at' => $a->published_at?->toIso8601String(),
            'has_attachment' => $a->attachment_path !== null,
            'attachment_name' => $a->attachment_name,
            'is_overdue' => $a->due_at !== null && $a->due_at->isPast(),
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
        ];

        if ($a->submissions_count !== null) {
            $data['submissions_count'] = (int) $a->submissions_count;
        }
        if (isset($a->graded_count)) {
            $data['graded_count'] = (int) $a->graded_count;
        }
        if ($withSummary) {
            $data['summary'] = self::summary($a);
        }
        if ($mySubmission !== null || func_num_args() === 2) {
            $data['my_submission'] = $mySubmission
                ? self::presentSubmission($mySubmission)
                : null;
            $data['submission_status'] = $mySubmission === null
                ? 'not_submitted'
                : ($mySubmission->isGraded() ? 'graded' : 'submitted');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public static function presentSubmission(Submission $s, bool $withStudent = false): array
    {
        $data = [
            'id' => $s->id,
            'assignment_id' => $s->assignment_id,
            'student_id' => $s->student_id,
            'content' => $s->content,
            'has_file' => $s->file_path !== null,
            'file_name' => $s->file_name,
            'submitted_at' => $s->submitted_at?->toIso8601String(),
            'is_late' => (bool) $s->is_late,
            'score' => $s->score !== null ? (float) $s->score : null,
            'feedback' => $s->feedback,
            'graded_by' => $s->graded_by,
            'graded_at' => $s->graded_at?->toIso8601String(),
            'status' => $s->isGraded() ? 'graded' : 'submitted',
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];

        if ($withStudent && $s->student) {
            $data['student'] = [
                'id' => $s->student->id,
                'name' => trim($s->student->first_name . ' ' . $s->student->last_name),
                'admission_number' => $s->student->admission_number,
                'class_id' => $s->student->class_id,
            ];
        }

        return $data;
    }

    /** Audit writes never block the business operation. */
    public static function audit(
        Request $request,
        string $action,
        string $modelType,
        int $modelId,
        ?array $old = null,
        ?array $new = null,
    ): void {
        try {
            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => $action,
                'model_type' => $modelType,
                'model_id' => $modelId,
                'old_values' => $old,
                'new_values' => $new,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }
    }
}

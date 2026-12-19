<?php

namespace App\Features\Documents\Services;

use App\Models\ApplicationDocument;
use App\Models\Assignment;
use App\Models\Document;
use App\Models\SchoolSetting;
use App\Models\Submission;
use Illuminate\Validation\ValidationException;

/**
 * Storage quotas for authenticated uploads (final-audit abuse fix).
 *
 * Limits come from school settings (storage_quota_mb_per_user /
 * storage_quota_mb_school; 0 = unlimited). Usage is summed from the
 * file_size metadata recorded at upload time across portal
 * documents, application documents and assignment submissions —
 * the three private-disk write paths. The check runs BEFORE the
 * file is stored, and the error names the quota and current usage
 * so the user knows deleting old files (or asking the office to
 * raise the quota) is the way out. Public CMS images (news /
 * gallery / events) are admin-only and not counted here.
 */
class StorageQuota
{
    /**
     * @throws ValidationException 422 when the upload would exceed
     *                             the per-user or whole-school quota
     */
    public static function assertCanStore(?int $userId, int $incomingBytes, ?int $applicationId = null): void
    {
        $settings = SchoolSetting::current();
        $perUserMb = (int) ($settings->storage_quota_mb_per_user ?? 0);
        $schoolMb = (int) ($settings->storage_quota_mb_school ?? 0);
        if ($perUserMb <= 0 && $schoolMb <= 0) {
            return;
        }

        if ($perUserMb > 0 && $userId !== null) {
            $used = self::userBytes($userId);
            if ($used + $incomingBytes > $perUserMb * 1024 * 1024) {
                throw ValidationException::withMessages([
                    'file' => 'Storage quota exceeded: your uploads use '
                        . self::mb($used) . ' MB of your ' . $perUserMb
                        . ' MB quota. Delete old documents or ask the school office to raise the quota.',
                ]);
            }
        }

        if ($schoolMb > 0) {
            $used = self::schoolBytes();
            if ($used + $incomingBytes > $schoolMb * 1024 * 1024) {
                throw ValidationException::withMessages([
                    'file' => 'School storage quota exceeded: uploads use '
                        . self::mb($used) . ' MB of the school\'s ' . $schoolMb
                        . ' MB quota. Ask the school office to free space or raise the quota.',
                ]);
            }
        }
    }

    public static function userBytes(int $userId): int
    {
        $documents = (int) Document::where('uploaded_by', $userId)->sum('file_size');
        $applicationDocuments = (int) ApplicationDocument::where('uploaded_by', $userId)->sum('file_size');
        // Submissions belong to a student record, not directly to a
        // user; count them through students.user_id.
        $submissions = (int) Submission::query()
            ->join('students', 'students.id', '=', 'submissions.student_id')
            ->where('students.user_id', $userId)
            ->sum('submissions.file_size');
        $attachments = (int) Assignment::query()
            ->join('teachers', 'teachers.id', '=', 'assignments.teacher_id')
            ->where('teachers.user_id', $userId)
            ->sum('assignments.attachment_size');

        return $documents + $applicationDocuments + $submissions + $attachments;
    }

    public static function schoolBytes(): int
    {
        return (int) Document::sum('file_size')
            + (int) ApplicationDocument::sum('file_size')
            + (int) Submission::sum('file_size')
            + (int) Assignment::sum('attachment_size');
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / (1024 * 1024), 1, '.', '');
    }
}

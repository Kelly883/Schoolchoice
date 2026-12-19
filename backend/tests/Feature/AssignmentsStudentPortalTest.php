<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Announcement;
use App\Models\Assignment;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\ParentModel;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Submission;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Assignments/submissions + student portal: teacher ownership,
 * publish/grade notifications + audit, student own-data scoping,
 * submit/resubmit/late/graded-lock, parent child-only reads, the
 * assignments_enabled toggle, and private-file IDOR.
 */
class AssignmentsStudentPortalTest extends TestCase
{
    // ------------------------------------------------------------------
    // Teacher create / ownership
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_creates_for_own_form_and_subject_classes_only(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $formClass = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $subjectClass = SchoolClass::create(['name' => 'JSS 2']);
        $subject = Subject::create([
            'name' => 'Mathematics', 'code' => 'MTH',
            'class_id' => $subjectClass->id, 'teacher_id' => $teacher->id,
        ]);
        $foreignClass = SchoolClass::create(['name' => 'SS 3']);
        $foreignSubject = Subject::create([
            'name' => 'Physics', 'code' => 'PHY', 'class_id' => $formClass->id,
        ]);

        $payload = [
            'title' => 'Fractions worksheet',
            'instructions' => 'Answer all questions.',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'max_score' => 20,
        ];

        // Form class, no subject: draft by default.
        $this->auth($token)->postJson('/api/v1/teacher/assignments',
            $payload + ['class_id' => $formClass->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.class_id', $formClass->id)
            ->assertJsonPath('data.max_score', 20);

        // Subject class with own subject.
        $this->auth($token)->postJson('/api/v1/teacher/assignments',
            $payload + ['class_id' => $subjectClass->id, 'subject_id' => $subject->id])
            ->assertCreated()
            ->assertJsonPath('data.subject_id', $subject->id);

        // Foreign class: 403. Own class but someone else's subject: 403.
        $this->auth($token)->postJson('/api/v1/teacher/assignments',
            $payload + ['class_id' => $foreignClass->id])->assertStatus(403);
        $this->auth($token)->postJson('/api/v1/teacher/assignments',
            $payload + ['class_id' => $formClass->id, 'subject_id' => $foreignSubject->id])
            ->assertStatus(403);
        // Own subject but wrong class pairing: 403.
        $this->auth($token)->postJson('/api/v1/teacher/assignments',
            $payload + ['class_id' => $formClass->id, 'subject_id' => $subject->id])
            ->assertStatus(403);

        $this->assertSame(2, Assignment::count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_lists_updates_and_deletes_only_own_assignments(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        [$otherToken, $otherTeacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $foreignClass = SchoolClass::create(['name' => 'SS 1']);
        $mine = $this->makeAssignment($teacher, $class);
        $theirs = $this->makeAssignment($otherTeacher, $class);

        $rows = $this->auth($token)->getJson('/api/v1/teacher/assignments')
            ->assertOk()->json('data');
        $this->assertSame([$mine->id], array_column($rows, 'id'));

        // Foreign assignment is invisible (404) for read/update/delete/publish.
        $this->auth($token)->getJson("/api/v1/teacher/assignments/{$theirs->id}")->assertStatus(404);
        $this->auth($token)->patchJson("/api/v1/teacher/assignments/{$theirs->id}",
            ['title' => 'Hijack'])->assertStatus(404);
        $this->auth($token)->deleteJson("/api/v1/teacher/assignments/{$theirs->id}")->assertStatus(404);
        $this->auth($token)->postJson("/api/v1/teacher/assignments/{$theirs->id}/publish")->assertStatus(404);

        // Cannot move own assignment to a foreign class.
        $this->auth($token)->patchJson("/api/v1/teacher/assignments/{$mine->id}",
            ['class_id' => $foreignClass->id])->assertStatus(403);

        $this->auth($token)->patchJson("/api/v1/teacher/assignments/{$mine->id}",
            ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.title', 'Renamed');

        // Published cannot be deleted; draft can.
        $this->auth($token)->postJson("/api/v1/teacher/assignments/{$mine->id}/publish")->assertOk();
        $this->auth($token)->deleteJson("/api/v1/teacher/assignments/{$mine->id}")->assertStatus(422);
        $draft = $this->makeAssignment($teacher, $class);
        $this->auth($token)->deleteJson("/api/v1/teacher/assignments/{$draft->id}")->assertOk();
        $this->assertDatabaseMissing('assignments', ['id' => $draft->id]);
        $this->assertNotNull($otherToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function publish_notifies_students_and_parents_once_and_audits(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        [$studentToken, $student, $studentUser] = $this->makeStudentUser($class);
        [$parentToken, $parent, $parentUser] = $this->makeParent();
        $student->update(['parent_id' => $parent->id]);
        // A classmate with no login and no parent: nothing to notify.
        $this->makeStudent(['class_id' => $class->id]);

        $assignment = $this->makeAssignment($teacher, $class, ['title' => 'Essay']);

        // Draft is invisible to the student.
        $this->auth($studentToken)->getJson('/api/v1/student/assignments')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->auth($studentToken)->getJson("/api/v1/student/assignments/{$assignment->id}")
            ->assertStatus(404);

        $this->auth($token)->postJson("/api/v1/teacher/assignments/{$assignment->id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');

        foreach ([$studentUser, $parentUser] as $user) {
            $this->assertSame(1, Notification::where('user_id', $user->id)
                ->where('category', 'assignments')
                ->where('dedupe_key', "assignment:{$assignment->id}:published")->count());
        }
        $this->assertTrue(AuditLog::where('action', 'assignment.published')
            ->where('model_id', $assignment->id)->exists());

        // Re-publish: no duplicate notifications.
        $this->auth($token)->postJson("/api/v1/teacher/assignments/{$assignment->id}/publish")->assertOk();
        $this->assertSame(2, Notification::where('category', 'assignments')->count());

        $this->auth($studentToken)->getJson('/api/v1/student/assignments')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.submission_status', 'not_submitted');
        $this->assertNotNull($parentToken);
    }

    // ------------------------------------------------------------------
    // Student submit / grade
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_submits_resubmits_late_and_is_locked_after_grading(): void
    {
        Storage::fake('private');
        [$teacherToken, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        [$studentToken, $student] = $this->makeStudentUser($class);
        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(),
            'due_at' => now()->addDay(), 'max_score' => 10,
        ]);

        // Empty submission rejected.
        $this->auth($studentToken)
            ->postJson("/api/v1/student/assignments/{$assignment->id}/submit", [])
            ->assertStatus(422);

        $this->auth($studentToken)
            ->postJson("/api/v1/student/assignments/{$assignment->id}/submit",
                ['content' => 'First attempt'])
            ->assertCreated()
            ->assertJsonPath('data.is_late', false)
            ->assertJsonPath('data.status', 'submitted');

        // Resubmission with a file replaces content/file.
        $response = $this->auth($studentToken)->post(
            "/api/v1/student/assignments/{$assignment->id}/submit",
            ['content' => 'Second attempt',
             'file' => UploadedFile::fake()->create('work.txt', 5, 'text/plain')]
        );
        $response->assertOk()
            ->assertJsonPath('data.content', 'Second attempt')
            ->assertJsonPath('data.has_file', true)
            ->assertJsonPath('data.file_name', 'work.txt');
        $this->assertSame(1, Submission::count());
        $submission = Submission::first();
        Storage::disk('private')->assertExists($submission->file_path);

        // Teacher sees roster + summary.
        $this->auth($teacherToken)
            ->getJson("/api/v1/teacher/assignments/{$assignment->id}/submissions")
            ->assertOk()
            ->assertJsonPath('data.summary.submitted_count', 1)
            ->assertJsonPath('data.summary.graded_count', 0)
            ->assertJsonPath('data.summary.missing_count', 0)
            ->assertJsonPath('data.students.0.submission_status', 'submitted');

        // Grade bounds + audit + notification, then locked.
        $this->auth($teacherToken)
            ->postJson("/api/v1/teacher/submissions/{$submission->id}/grade", ['score' => 11])
            ->assertStatus(422);
        $this->auth($teacherToken)
            ->postJson("/api/v1/teacher/submissions/{$submission->id}/grade",
                ['score' => 8, 'feedback' => 'Good work'])
            ->assertOk()
            ->assertJsonPath('data.score', 8)
            ->assertJsonPath('data.status', 'graded');
        $this->assertTrue(AuditLog::where('action', 'submission.graded')
            ->where('model_id', $submission->id)->exists());
        $this->assertSame(1, Notification::where('user_id', $student->user_id)
            ->where('category', 'assignments')
            ->where('dedupe_key', 'like', "submission:{$submission->id}:graded:%")->count());

        $this->auth($studentToken)
            ->postJson("/api/v1/student/assignments/{$assignment->id}/submit",
                ['content' => 'Too late to change'])
            ->assertStatus(422);
        $this->assertSame('Second attempt', $submission->fresh()->content);

        // Re-grade renotifies (new score in the dedupe key).
        $this->auth($teacherToken)
            ->postJson("/api/v1/teacher/submissions/{$submission->id}/grade",
                ['score' => 9, 'feedback' => 'Revised'])
            ->assertOk();
        $this->assertSame(2, Notification::where('user_id', $student->user_id)
            ->where('category', 'assignments')
            ->where('dedupe_key', 'like', "submission:{$submission->id}:graded:%")->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function late_submission_is_accepted_and_flagged(): void
    {
        [, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        [$studentToken] = $this->makeStudentUser($class);
        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now()->subDays(3),
            'due_at' => now()->subDay(),
        ]);

        $this->auth($studentToken)
            ->postJson("/api/v1/student/assignments/{$assignment->id}/submit",
                ['content' => 'Sorry, late'])
            ->assertCreated()
            ->assertJsonPath('data.is_late', true);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_sees_only_own_class_assignments_and_files(): void
    {
        Storage::fake('private');
        [, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $otherClass = SchoolClass::create(['name' => 'JSS 2']);
        [$tokenA, $studentA] = $this->makeStudentUser($class);
        [$tokenB] = $this->makeStudentUser($class);

        $own = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(),
        ]);
        $foreign = $this->makeAssignment($teacher, $otherClass, [
            'status' => 'published', 'published_at' => now(),
        ]);

        $rows = $this->auth($tokenA)->getJson('/api/v1/student/assignments')
            ->assertOk()->json('data');
        $this->assertSame([$own->id], array_column($rows, 'id'));
        $this->auth($tokenA)->getJson("/api/v1/student/assignments/{$foreign->id}")
            ->assertStatus(404);
        $this->auth($tokenA)->postJson("/api/v1/student/assignments/{$foreign->id}/submit",
            ['content' => 'x'])->assertStatus(404);

        // A submits a file; B cannot download it (B has no submission).
        $this->auth($tokenA)->post("/api/v1/student/assignments/{$own->id}/submit", [
            'file' => UploadedFile::fake()->create('a-work.txt', 5, 'text/plain'),
        ])->assertCreated();
        $this->auth($tokenB)
            ->get("/api/v1/student/assignments/{$own->id}/submission/file")
            ->assertStatus(404);
        $download = $this->auth($tokenA)
            ->get("/api/v1/student/assignments/{$own->id}/submission/file");
        $download->assertOk();
        $this->assertStringContainsString('a-work.txt',
            $download->headers->get('content-disposition') ?? '');

        // Another teacher cannot grade or download the submission.
        [$otherTeacherToken] = $this->makeTeacher();
        $submission = Submission::where('student_id', $studentA->id)->first();
        $this->auth($otherTeacherToken)
            ->postJson("/api/v1/teacher/submissions/{$submission->id}/grade", ['score' => 5])
            ->assertStatus(404);
        $this->auth($otherTeacherToken)
            ->get("/api/v1/teacher/submissions/{$submission->id}/file")
            ->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function upload_type_and_size_are_validated(): void
    {
        Storage::fake('private');
        [$teacherToken, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        [$studentToken] = $this->makeStudentUser($class);
        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(),
        ]);

        // Executable submission file rejected.
        $this->auth($studentToken)->post("/api/v1/student/assignments/{$assignment->id}/submit", [
            'file' => UploadedFile::fake()->create('evil.exe', 5, 'application/x-msdownload'),
        ])->assertStatus(422);
        $this->assertSame(0, Submission::count());

        // Executable teacher attachment rejected; PDF accepted + downloadable.
        $this->auth($teacherToken)->post('/api/v1/teacher/assignments', [
            'class_id' => $class->id, 'title' => 'Bad', 'due_at' => now()->addDay()->toIso8601String(),
            'attachment' => UploadedFile::fake()->create('evil.exe', 5, 'application/x-msdownload'),
        ])->assertStatus(422);

        $created = $this->auth($teacherToken)->post('/api/v1/teacher/assignments', [
            'class_id' => $class->id, 'title' => 'With sheet',
            'due_at' => now()->addDay()->toIso8601String(), 'status' => 'published',
            'attachment' => UploadedFile::fake()->create('sheet.pdf', 20, 'application/pdf'),
        ]);
        $created->assertCreated()
            ->assertJsonPath('data.has_attachment', true)
            ->assertJsonPath('data.attachment_name', 'sheet.pdf');
        $id = $created->json('data.id');
        $this->auth($studentToken)->get("/api/v1/student/assignments/{$id}/attachment")
            ->assertOk();
        $this->auth($teacherToken)->get("/api/v1/teacher/assignments/{$id}/attachment")
            ->assertOk();
    }

    // ------------------------------------------------------------------
    // Parent + admin
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_reads_only_own_child_assignments_and_grades(): void
    {
        [, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        [$parentToken, $parent] = $this->makeParent();
        $child = $this->makeStudent(['class_id' => $class->id, 'parent_id' => $parent->id]);
        $otherChild = $this->makeStudent(['class_id' => $class->id]);
        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(), 'max_score' => 10,
        ]);
        $draft = $this->makeAssignment($teacher, $class);
        Submission::create([
            'assignment_id' => $assignment->id, 'student_id' => $child->id,
            'content' => 'Mine', 'submitted_at' => now(), 'is_late' => false,
            'score' => 7, 'feedback' => 'Well done', 'graded_at' => now(),
        ]);
        Submission::create([
            'assignment_id' => $assignment->id, 'student_id' => $otherChild->id,
            'content' => 'Secret other child', 'submitted_at' => now(), 'is_late' => false,
        ]);

        $rows = $this->auth($parentToken)
            ->getJson("/api/v1/parent/assignments?student_id={$child->id}")
            ->assertOk()->json('data');
        $this->assertSame([$assignment->id], array_column($rows, 'id'));
        $this->assertSame(7, $rows[0]['my_submission']['score']);

        $detail = $this->auth($parentToken)
            ->getJson("/api/v1/parent/assignments/{$assignment->id}?student_id={$child->id}")
            ->assertOk();
        $this->assertStringNotContainsString('Secret other child', $detail->getContent());

        // Foreign child id and draft assignment: 404.
        $this->auth($parentToken)
            ->getJson("/api/v1/parent/assignments?student_id={$otherChild->id}")
            ->assertStatus(404);
        $this->auth($parentToken)
            ->getJson("/api/v1/parent/assignments/{$draft->id}?student_id={$child->id}")
            ->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_oversight_lists_and_summarises(): void
    {
        [, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $student = $this->makeStudent(['class_id' => $class->id]);
        $this->makeStudent(['class_id' => $class->id]);
        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(),
        ]);
        Submission::create([
            'assignment_id' => $assignment->id, 'student_id' => $student->id,
            'content' => 'x', 'submitted_at' => now(), 'score' => 6, 'graded_at' => now(),
        ]);
        $adminToken = $this->tokenFor('school_admin');

        $this->auth($adminToken)->getJson('/api/v1/admin/assignments')
            ->assertOk()
            ->assertJsonPath('assignments_enabled', true)
            ->assertJsonPath('data.0.submissions_count', 1)
            ->assertJsonPath('data.0.graded_count', 1);
        $this->auth($adminToken)
            ->getJson("/api/v1/admin/assignments?teacher_id={$teacher->id}&status=draft")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->auth($adminToken)->getJson("/api/v1/admin/assignments/{$assignment->id}")
            ->assertOk()
            ->assertJsonPath('data.summary.students_count', 2)
            ->assertJsonPath('data.summary.missing_count', 1)
            ->assertJsonPath('data.summary.average_score', 6)
            ->assertJsonCount(1, 'data.submissions');

        // Teachers/parents/students cannot use admin oversight.
        [$teacherToken] = $this->makeTeacher();
        $this->auth($teacherToken)->getJson('/api/v1/admin/assignments')->assertStatus(403);
    }

    // ------------------------------------------------------------------
    // Toggle
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function toggle_off_blocks_teacher_student_parent_but_not_admin(): void
    {
        [$teacherToken, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        [$studentToken, $student] = $this->makeStudentUser($class);
        [$parentToken, $parent] = $this->makeParent();
        $student->update(['parent_id' => $parent->id]);
        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(),
        ]);
        $adminToken = $this->tokenFor('super_admin');

        // Default on, exposed publicly, preference category exists.
        $this->getJson('/api/v1/settings/school')->assertOk()
            ->assertJsonPath('data.assignments_enabled', true);
        $prefs = $this->auth($studentToken)->getJson('/api/v1/notifications/preferences')
            ->assertOk()->json('data');
        $this->assertContains('assignments', array_column($prefs, 'category'));
        $this->auth($studentToken)->putJson('/api/v1/notifications/preferences', [
            'preferences' => [[
                'category' => 'assignments', 'email_enabled' => false, 'in_app_enabled' => true,
            ]],
        ])->assertOk();

        // Admin turns it off via settings.
        $settings = SchoolSetting::current();
        $this->auth($adminToken)->putJson('/api/v1/admin/settings/school', [
            'school_name' => $settings->school_name,
            'assignments_enabled' => false,
        ])->assertOk()->assertJsonPath('data.assignments_enabled', false);
        $this->getJson('/api/v1/settings/school')
            ->assertJsonPath('data.assignments_enabled', false);

        foreach ([
            [$teacherToken, '/api/v1/teacher/assignments'],
            [$studentToken, '/api/v1/student/assignments'],
            [$parentToken, "/api/v1/parent/assignments?student_id={$student->id}"],
        ] as [$token, $url]) {
            $this->auth($token)->getJson($url)->assertStatus(403)
                ->assertJsonPath('message', 'Assignments are currently disabled.');
        }
        $this->auth($studentToken)
            ->postJson("/api/v1/student/assignments/{$assignment->id}/submit", ['content' => 'x'])
            ->assertStatus(403);

        // Admin oversight and the rest of the student portal still work.
        $this->auth($adminToken)->getJson('/api/v1/admin/assignments')
            ->assertOk()->assertJsonPath('assignments_enabled', false)
            ->assertJsonCount(1, 'data');
        $this->auth($studentToken)->getJson('/api/v1/student/dashboard')
            ->assertOk()
            ->assertJsonPath('data.assignments_enabled', false)
            ->assertJsonCount(0, 'data.assignments_due_soon');
    }

    // ------------------------------------------------------------------
    // Student portal scoping
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_portal_shows_only_own_published_data(): void
    {
        Storage::fake('private');
        [, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $otherClass = SchoolClass::create(['name' => 'JSS 2']);
        [$token, $student, $user] = $this->makeStudentUser($class);
        $classmate = $this->makeStudent(['class_id' => $class->id]);
        $subject = Subject::create([
            'name' => 'English', 'code' => 'ENG',
            'class_id' => $class->id, 'teacher_id' => $teacher->id,
        ]);

        // Results: mine published + mine unpublished + classmate's.
        Result::create(['student_id' => $student->id, 'subject_id' => $subject->id,
            'score' => 80, 'max_score' => 100, 'grade' => 'A', 'published_at' => now()]);
        Result::create(['student_id' => $student->id, 'subject_id' => $subject->id,
            'score' => 10, 'max_score' => 100, 'grade' => 'F', 'published_at' => null,
            'term_id' => null]);
        // (second row would clash on unique if same term; give it a term below)

        Attendance::create(['student_id' => $student->id, 'class_id' => $class->id,
            'date' => now()->subDay()->toDateString(), 'status' => 'present']);
        Attendance::create(['student_id' => $student->id, 'class_id' => $class->id,
            'date' => now()->subDays(2)->toDateString(), 'status' => 'absent']);
        Attendance::create(['student_id' => $classmate->id, 'class_id' => $class->id,
            'date' => now()->subDay()->toDateString(), 'status' => 'present']);

        TimetableEntry::create(['class_id' => $class->id, 'subject_id' => $subject->id,
            'teacher_id' => $teacher->id, 'day_of_week' => (int) now()->isoWeekday(),
            'start_time' => '08:00', 'end_time' => '09:00', 'room' => 'A1']);

        $mkAnnouncement = fn (array $attrs) => Announcement::create(array_merge([
            'title' => 'News', 'content' => 'Body', 'audience' => 'all',
            'is_published' => true, 'published_at' => now()->subHour(),
        ], $attrs));
        $mkAnnouncement(['title' => 'For all']);
        $mkAnnouncement(['title' => 'For my class', 'audience' => 'class', 'class_id' => $class->id]);
        $mkAnnouncement(['title' => 'For parents', 'audience' => 'parents']);
        $mkAnnouncement(['title' => 'For teachers', 'audience' => 'teachers']);
        $mkAnnouncement(['title' => 'Other class', 'audience' => 'class', 'class_id' => $otherClass->id]);
        $mkAnnouncement(['title' => 'Draft news', 'is_published' => false]);

        Storage::disk('private')->put('documents/portal/mine.pdf', 'mine');
        Storage::disk('private')->put('documents/portal/theirs.pdf', 'theirs');
        $myDoc = Document::create(['title' => 'My report', 'file_path' => 'documents/portal/mine.pdf',
            'file_name' => 'mine.pdf', 'student_id' => $student->id, 'access_level' => 'private',
            'uploaded_at' => now()]);
        $theirDoc = Document::create(['title' => 'Their report', 'file_path' => 'documents/portal/theirs.pdf',
            'file_name' => 'theirs.pdf', 'student_id' => $classmate->id, 'access_level' => 'private',
            'uploaded_at' => now()]);

        $assignment = $this->makeAssignment($teacher, $class, [
            'status' => 'published', 'published_at' => now(), 'due_at' => now()->addDay(),
        ]);

        $dashboard = $this->auth($token)->getJson('/api/v1/student/dashboard')->assertOk();
        $dashboard->assertJsonPath('data.profile.id', $student->id)
            ->assertJsonPath('data.class.id', $class->id)
            ->assertJsonPath('data.attendance_summary.total_marked', 2)
            ->assertJsonPath('data.attendance_summary.attendance_percentage', 50)
            ->assertJsonCount(1, 'data.today.timetable')
            ->assertJsonCount(1, 'data.recent_results')
            ->assertJsonCount(1, 'data.assignments_due_soon')
            ->assertJsonPath('data.assignments_due_soon.0.id', $assignment->id);
        $titles = array_column($dashboard->json('data.announcements'), 'title');
        sort($titles);
        $this->assertSame(['For all', 'For my class'], $titles);
        $this->assertStringNotContainsString('invoice', strtolower($dashboard->getContent()));

        $this->auth($token)->getJson('/api/v1/student/results')->assertOk()
            ->assertJsonPath('data.summary.published_results', 1)
            ->assertJsonPath('data.results.0.score', 80);
        $this->auth($token)->getJson('/api/v1/student/attendance')->assertOk()
            ->assertJsonCount(2, 'data.records')
            ->assertJsonPath('data.summary.counts.present', 1);
        $this->auth($token)->getJson('/api/v1/student/timetable')->assertOk()
            ->assertJsonCount(1, 'data.entries');
        $announcements = $this->auth($token)->getJson('/api/v1/student/announcements')
            ->assertOk()->json('data');
        $this->assertCount(2, $announcements);

        $docs = $this->auth($token)->getJson('/api/v1/student/documents')
            ->assertOk()->json('data');
        $this->assertSame([$myDoc->id], array_column($docs, 'id'));
        $this->auth($token)->get("/api/v1/student/documents/{$myDoc->id}/download")->assertOk();
        $this->auth($token)->get("/api/v1/student/documents/{$theirDoc->id}/download")
            ->assertStatus(404);

        // Profile: name only; password change delegates to auth.
        $this->auth($token)->getJson('/api/v1/student/me')->assertOk()
            ->assertJsonPath('data.email', $user->email);
        $this->auth($token)->patchJson('/api/v1/student/profile', ['name' => 'New Name'])
            ->assertOk()->assertJsonPath('data.name', 'New Name');
        $this->assertSame('New Name', $user->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_password_change_and_unlinked_account(): void
    {
        $class = SchoolClass::create(['name' => 'JSS 1']);
        $user = User::factory()->create([
            'role' => 'student', 'password' => Hash::make('current-password'),
        ]);
        $this->makeStudent(['class_id' => $class->id, 'user_id' => $user->id]);
        $token = $this->createToken($user);

        $this->auth($token)->postJson('/api/v1/student/password/change', [
            'current_password' => 'wrong-password',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertStatus(422);
        $this->auth($token)->postJson('/api/v1/student/password/change', [
            'current_password' => 'current-password',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertOk();
        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));

        // Student role with no linked record: 403 everywhere.
        $unlinked = $this->tokenFor('student');
        $this->auth($unlinked)->getJson('/api/v1/student/me')->assertStatus(403);
        $this->auth($unlinked)->getJson('/api/v1/student/dashboard')->assertStatus(403);
        $this->auth($unlinked)->getJson('/api/v1/student/assignments')->assertStatus(403);

        // Role gates: student cannot use teacher/parent assignment routes.
        $this->auth($token)->getJson('/api/v1/teacher/assignments')->assertStatus(403);
        $this->auth($token)->getJson('/api/v1/parent/assignments')->assertStatus(403);
        $this->auth($token)->getJson('/api/v1/student/invoices')->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function auth(string $token): static
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    /** @return array{0: string, 1: Teacher, 2: User} */
    private function makeTeacher(): array
    {
        $user = User::factory()->create(['role' => 'teacher']);
        $teacher = Teacher::create(['user_id' => $user->id, 'status' => 'active']);

        return [$this->createToken($user), $teacher, $user];
    }

    /** @return array{0: string, 1: Student, 2: User} */
    private function makeStudentUser(SchoolClass $class): array
    {
        $user = User::factory()->create(['role' => 'student']);
        $student = $this->makeStudent(['class_id' => $class->id, 'user_id' => $user->id]);

        return [$this->createToken($user), $student, $user];
    }

    /** @return array{0: string, 1: ParentModel, 2: User} */
    private function makeParent(): array
    {
        $user = User::factory()->create(['role' => 'parent']);
        $parent = ParentModel::create(['user_id' => $user->id]);

        return [$this->createToken($user), $parent, $user];
    }

    private function makeStudent(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'admission_number' => 'ADM-' . strtoupper(Str::random(8)),
            'first_name' => 'Test', 'last_name' => 'Child',
            'date_of_birth' => '2015-01-01', 'gender' => 'female',
            'status' => 'active',
        ], $attrs));
    }

    private function makeAssignment(Teacher $teacher, SchoolClass $class, array $attrs = []): Assignment
    {
        return Assignment::create(array_merge([
            'class_id' => $class->id,
            'teacher_id' => $teacher->id,
            'title' => 'Homework ' . Str::random(6),
            'instructions' => 'Do it.',
            'due_at' => now()->addDays(2),
            'max_score' => 100,
            'status' => 'draft',
        ], $attrs));
    }

    private function tokenFor(string $role): string
    {
        return $this->createToken(User::factory()->create(['role' => $role]));
    }

    private function createToken(User $user): string
    {
        $token = Str::random(64);
        Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(480),
        ]);

        return $token;
    }
}

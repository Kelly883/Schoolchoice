<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\ParentModel;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Teacher portal: teacher-scoped classes/students/attendance/results/
 * timetable/announcements, the publish gate (teacher entry is always
 * unpublished, published edits blocked), the 'teachers' announcement
 * audience not leaking to parents, and role gates in both directions.
 */
class TeacherPortalTest extends TestCase
{
    // ------------------------------------------------------------------
    // Profile + password
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_reads_and_updates_own_profile(): void
    {
        [$token, $teacher, $user] = $this->makeTeacher();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/me')
            ->assertOk()
            ->assertJsonPath('data.id', $teacher->id)
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.role', 'teacher');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->patchJson('/api/v1/teacher/profile', [
                'name' => 'Renamed Teacher',
                'phone' => '08030000000',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed Teacher')
            ->assertJsonPath('data.phone', '08030000000');

        $this->assertSame('Renamed Teacher', $user->fresh()->name);
        $this->assertSame('08030000000', $teacher->fresh()->phone);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_password_change_requires_current_and_revokes_other_sessions(): void
    {
        $user = User::factory()->create([
            'role' => 'teacher',
            'password' => Hash::make('current-password'),
        ]);
        Teacher::create(['user_id' => $user->id, 'status' => 'active']);
        $token = $this->createToken($user);
        $otherToken = $this->createToken($user);

        // Wrong current password: 422, nothing changes.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/password/change', [
                'current_password' => 'wrong-password',
                'password' => 'new-password-1',
                'password_confirmation' => 'new-password-1',
            ])
            ->assertStatus(422);
        $this->assertTrue(Hash::check('current-password', $user->fresh()->password));

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/password/change', [
                'current_password' => 'current-password',
                'password' => 'new-password-1',
                'password_confirmation' => 'new-password-1',
            ])
            ->assertOk();
        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));

        // Other session revoked, current session still works.
        $this->withHeader('Authorization', 'Bearer ' . $otherToken)
            ->getJson('/api/v1/teacher/me')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/me')->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_role_without_linked_profile_is_denied(): void
    {
        $token = $this->tokenFor('teacher');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/me')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/dashboard')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/my-classes')->assertStatus(403);
    }

    // ------------------------------------------------------------------
    // Classes + students (IDOR + limited fields)
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function my_classes_covers_form_and_subject_classes_only(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $formClass = SchoolClass::create(['name' => 'JSS 1', 'section' => 'A', 'teacher_id' => $teacher->id]);
        $subjectClass = SchoolClass::create(['name' => 'JSS 2']);
        Subject::create(['name' => 'Mathematics', 'code' => 'MTH', 'class_id' => $subjectClass->id, 'teacher_id' => $teacher->id]);
        SchoolClass::create(['name' => 'SS 3']); // foreign
        $this->makeStudent(['class_id' => $formClass->id]);
        $this->makeStudent(['class_id' => $formClass->id]);
        $this->makeStudent(['class_id' => $subjectClass->id]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/my-classes')->assertOk();

        $classes = collect($response->json('data'))->keyBy('id');
        $this->assertEqualsCanonicalizing(
            [$formClass->id, $subjectClass->id],
            $classes->keys()->all()
        );
        $this->assertTrue($classes[$formClass->id]['is_form_class']);
        $this->assertSame(2, $classes[$formClass->id]['students_count']);
        $this->assertFalse($classes[$subjectClass->id]['is_form_class']);
        $this->assertSame('Mathematics', $classes[$subjectClass->id]['subjects'][0]['name']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function class_students_are_own_class_only_with_limited_fields(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $ownClass = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $foreignClass = SchoolClass::create(['name' => 'SS 1']);
        $parentUser = User::factory()->create(['role' => 'parent']);
        $parent = ParentModel::create(['user_id' => $parentUser->id, 'phone' => '08039999999']);
        $student = $this->makeStudent(['class_id' => $ownClass->id, 'parent_id' => $parent->id]);
        $this->makeStudent(['class_id' => $foreignClass->id]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/classes/{$ownClass->id}/students")
            ->assertOk();
        $rows = $response->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($student->id, $rows[0]['id']);

        // Limited fields: no parent contact, no payment/fee keys at all.
        foreach (['parent_id', 'parent', 'parent_phone', 'parent_email', 'phone', 'email',
                  'invoices', 'payments', 'fees', 'balance', 'date_of_birth'] as $key) {
            $this->assertArrayNotHasKey($key, $rows[0], "student payload leaked {$key}");
        }
        $this->assertStringNotContainsString('08039999999', $response->getContent());

        // Foreign class: students and detail both 403.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/classes/{$foreignClass->id}/students")
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/classes/{$foreignClass->id}")
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/classes/{$ownClass->id}")
            ->assertOk()->assertJsonPath('data.id', $ownClass->id);
    }

    // ------------------------------------------------------------------
    // Attendance (existing roster/mark + new summary)
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_attendance_is_own_class_only_and_idempotent(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $ownClass = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $foreignClass = SchoolClass::create(['name' => 'SS 1']);
        $student = $this->makeStudent(['class_id' => $ownClass->id]);
        $foreignStudent = $this->makeStudent(['class_id' => $foreignClass->id]);
        $date = now()->toDateString();

        // Mark own class, then re-mark: still one row (upsert).
        foreach (['present', 'late'] as $status) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/teacher/attendance/mark', [
                    'class_id' => $ownClass->id, 'date' => $date,
                    'records' => [['student_id' => $student->id, 'status' => $status]],
                ])->assertOk();
        }
        $this->assertSame(1, Attendance::where('student_id', $student->id)->count());
        $this->assertSame('late', Attendance::where('student_id', $student->id)->value('status'));

        // Roster for own class; foreign roster/mark/summary are 403.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/attendance/roster?class_id={$ownClass->id}&date={$date}")
            ->assertOk()->assertJsonPath('data.students.0.status', 'late');
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/attendance/roster?class_id={$foreignClass->id}&date={$date}")
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/attendance/mark', [
                'class_id' => $foreignClass->id, 'date' => $date,
                'records' => [['student_id' => $foreignStudent->id, 'status' => 'present']],
            ])->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/attendance/summary?class_id={$foreignClass->id}")
            ->assertStatus(403);

        // Future dates and out-of-class students are rejected.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/attendance/mark', [
                'class_id' => $ownClass->id,
                'date' => now()->addDay()->toDateString(),
                'records' => [['student_id' => $student->id, 'status' => 'present']],
            ])->assertStatus(422);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/attendance/mark', [
                'class_id' => $ownClass->id, 'date' => $date,
                'records' => [['student_id' => $foreignStudent->id, 'status' => 'present']],
            ])->assertStatus(422);

        // Summary reflects only own classes.
        $summary = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/attendance/summary?from=' . now()->subDays(7)->toDateString()
                . '&to=' . $date)
            ->assertOk();
        $rows = collect($summary->json('data'))->keyBy('class_id');
        $this->assertArrayHasKey($ownClass->id, $rows->all());
        $this->assertArrayNotHasKey($foreignClass->id, $rows->all());
        $this->assertSame(1, $rows[$ownClass->id]['counts']['late']);
        $this->assertEquals(100.0, $rows[$ownClass->id]['attendance_percentage']);
    }

    // ------------------------------------------------------------------
    // Results entry + publish gate
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_enters_results_unpublished_and_parent_cannot_see_them(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 2']);
        $subject = Subject::create(['name' => 'Mathematics', 'class_id' => $class->id, 'teacher_id' => $teacher->id]);
        $term = Term::where('is_current', true)->firstOrFail();
        $parentUser = User::factory()->create(['role' => 'parent']);
        $parent = ParentModel::create(['user_id' => $parentUser->id]);
        $student = $this->makeStudent(['class_id' => $class->id, 'parent_id' => $parent->id]);

        // Grid before entry: student present, no result yet.
        $grid = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/results/grid?class_id={$class->id}&subject_id={$subject->id}&term_id={$term->id}")
            ->assertOk();
        $this->assertNull($grid->json('data.students.0.result'));

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $class->id, 'subject_id' => $subject->id, 'term_id' => $term->id,
                'max_score' => 100,
                'entries' => [['student_id' => $student->id, 'score' => 85, 'remarks' => 'Strong']],
            ])
            ->assertOk()
            ->assertJsonPath('data.0.grade', 'A') // server-computed
            ->assertJsonPath('data.0.published', false);

        $result = Result::where('student_id', $student->id)->firstOrFail();
        $this->assertNull($result->published_at);

        // Parent sees nothing until an admin publishes.
        $parentToken = $this->createToken($parentUser);
        $parentView = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/results')->assertOk();
        $this->assertSame(0, $parentView->json('data.0.summary.published_results'));

        // Teacher has no publish route: admin publish endpoint is 403,
        // and no teacher publish endpoint exists.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/admin/results/{$result->id}/publish")
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/teacher/results/{$result->id}/publish")
            ->assertStatus(404);

        // Admin publishes; only then does the parent see it.
        $adminToken = $this->tokenFor('school_admin');
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/v1/admin/results/{$result->id}/publish")->assertOk();
        $parentView = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/results')->assertOk();
        $this->assertSame(1, $parentView->json('data.0.summary.published_results'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_cannot_edit_published_result_until_admin_unpublishes(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 2']);
        $subject = Subject::create(['name' => 'English', 'class_id' => $class->id, 'teacher_id' => $teacher->id]);
        $term = Term::where('is_current', true)->firstOrFail();
        $student = $this->makeStudent(['class_id' => $class->id]);
        $result = Result::create([
            'student_id' => $student->id, 'subject_id' => $subject->id, 'term_id' => $term->id,
            'score' => 70, 'max_score' => 100, 'grade' => 'A',
            'published_at' => now(), 'published_by' => User::factory()->create(['role' => 'school_admin'])->id,
        ]);

        // Grid shows the row as published (UI locks it)...
        $grid = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/results/grid?class_id={$class->id}&subject_id={$subject->id}&term_id={$term->id}")
            ->assertOk();
        $this->assertTrue($grid->json('data.students.0.result.published'));

        // ...and the API blocks the edit with 422, score unchanged.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $class->id, 'subject_id' => $subject->id, 'term_id' => $term->id,
                'entries' => [['student_id' => $student->id, 'score' => 10]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['entries']);
        $this->assertEquals(70.0, (float) $result->fresh()->score);
        $this->assertNotNull($result->fresh()->published_at);

        // After admin unpublishes, the teacher can correct it (still unpublished).
        $adminToken = $this->tokenFor('school_admin');
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/v1/admin/results/{$result->id}/unpublish")->assertOk();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $class->id, 'subject_id' => $subject->id, 'term_id' => $term->id,
                'entries' => [['student_id' => $student->id, 'score' => 65]],
            ])->assertOk();
        $this->assertEquals(65.0, (float) $result->fresh()->score);
        $this->assertNull($result->fresh()->published_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_results_are_scoped_to_subjects_they_teach_in_that_class(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        [, $otherTeacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'JSS 2']);
        $otherClass = SchoolClass::create(['name' => 'JSS 3']);
        $ownSubject = Subject::create(['name' => 'Mathematics', 'class_id' => $class->id, 'teacher_id' => $teacher->id]);
        $foreignSubject = Subject::create(['name' => 'Physics', 'class_id' => $class->id, 'teacher_id' => $otherTeacher->id]);
        $term = Term::where('is_current', true)->firstOrFail();
        $student = $this->makeStudent(['class_id' => $class->id]);
        $outsider = $this->makeStudent(['class_id' => $otherClass->id]);

        // Another teacher's subject in the same class: grid + bulk 403.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/teacher/results/grid?class_id={$class->id}&subject_id={$foreignSubject->id}&term_id={$term->id}")
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $class->id, 'subject_id' => $foreignSubject->id, 'term_id' => $term->id,
                'entries' => [['student_id' => $student->id, 'score' => 50]],
            ])->assertStatus(403);

        // Own subject but wrong class pairing: 403.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $otherClass->id, 'subject_id' => $ownSubject->id, 'term_id' => $term->id,
                'entries' => [['student_id' => $outsider->id, 'score' => 50]],
            ])->assertStatus(403);

        // Out-of-class student and over-max score: 422, nothing written.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $class->id, 'subject_id' => $ownSubject->id, 'term_id' => $term->id,
                'entries' => [['student_id' => $outsider->id, 'score' => 50]],
            ])->assertStatus(422);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/teacher/results/bulk', [
                'class_id' => $class->id, 'subject_id' => $ownSubject->id, 'term_id' => $term->id,
                'max_score' => 100,
                'entries' => [['student_id' => $student->id, 'score' => 101]],
            ])->assertStatus(422);
        $this->assertSame(0, Result::count());

        // Options list only the teacher's own assignments.
        $options = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/results/options')->assertOk();
        $subjectIds = collect($options->json('data.assignments'))->pluck('subject_id')->all();
        $this->assertSame([$ownSubject->id], $subjectIds);
        $this->assertNotEmpty($options->json('data.terms'));
    }

    // ------------------------------------------------------------------
    // Timetable + dashboard
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_timetable_and_dashboard_show_only_own_entries(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        [, $otherTeacher] = $this->makeTeacher();
        $formClass = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $subject = Subject::create(['name' => 'Mathematics', 'class_id' => $formClass->id, 'teacher_id' => $teacher->id]);
        $todayDow = (int) now()->isoWeekday();
        $mine = TimetableEntry::create([
            'class_id' => $formClass->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
            'day_of_week' => $todayDow, 'start_time' => '08:00', 'end_time' => '08:40', 'room' => 'A1',
        ]);
        TimetableEntry::create([
            'class_id' => $formClass->id, 'subject_id' => $subject->id, 'teacher_id' => $otherTeacher->id,
            'day_of_week' => $todayDow, 'start_time' => '09:00', 'end_time' => '09:40',
        ]);
        $student = $this->makeStudent(['class_id' => $formClass->id]);

        $timetable = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/timetable')->assertOk();
        $this->assertSame([$mine->id], collect($timetable->json('data.entries'))->pluck('id')->all());
        $todayGroup = collect($timetable->json('data.days'))->firstWhere('day_of_week', $todayDow);
        $this->assertCount(1, $todayGroup['entries']);

        // Dashboard: today's lesson + register not yet marked, then marked.
        $dashboard = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/dashboard')->assertOk();
        $this->assertCount(1, $dashboard->json('data.today.lessons'));
        $this->assertFalse($dashboard->json('data.today.attendance.0.complete'));

        Attendance::create([
            'student_id' => $student->id, 'class_id' => $formClass->id,
            'date' => now()->toDateString(), 'status' => 'present',
        ]);
        $dashboard = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/dashboard')->assertOk();
        $this->assertTrue($dashboard->json('data.today.attendance.0.complete'));
    }

    // ------------------------------------------------------------------
    // Announcements audience
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_announcements_feed_and_teachers_audience_never_reaches_parents(): void
    {
        [$token, $teacher] = $this->makeTeacher();
        $ownClass = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacher->id]);
        $foreignClass = SchoolClass::create(['name' => 'SS 1']);
        $admin = User::factory()->create(['role' => 'school_admin']);

        $mk = fn (array $attrs) => Announcement::create([
            'title' => 'Notice', 'content' => 'Body', 'audience' => 'all',
            'published_by' => $admin->id, 'is_published' => true,
            'published_at' => now()->subHour(), ...$attrs,
        ]);
        $all = $mk(['title' => 'For everyone']);
        $teachers = $mk(['title' => 'Staff only', 'audience' => 'teachers']);
        $parents = $mk(['title' => 'Parents only', 'audience' => 'parents']);
        $ownClassNotice = $mk(['title' => 'Own class', 'audience' => 'class', 'class_id' => $ownClass->id]);
        $foreignClassNotice = $mk(['title' => 'Foreign class', 'audience' => 'class', 'class_id' => $foreignClass->id]);
        $mk(['title' => 'Draft', 'audience' => 'teachers', 'is_published' => false, 'published_at' => null]);
        $mk(['title' => 'Scheduled', 'audience' => 'teachers', 'published_at' => now()->addDay()]);
        $mk(['title' => 'Expired', 'audience' => 'teachers', 'expires_at' => now()->subHour()]);

        $feed = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/teacher/announcements')->assertOk();
        $ids = collect($feed->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing(
            [$all->id, $teachers->id, $ownClassNotice->id],
            $ids
        );

        // Parent feed must not contain the teachers-audience item (nor
        // class notices for classes their children are not in).
        $parentUser = User::factory()->create(['role' => 'parent']);
        ParentModel::create(['user_id' => $parentUser->id]);
        $parentFeed = $this->withHeader('Authorization', 'Bearer ' . $this->createToken($parentUser))
            ->getJson('/api/v1/parent/announcements')->assertOk();
        $parentIds = collect($parentFeed->json('data'))->pluck('id')->all();
        $this->assertContains($all->id, $parentIds);
        $this->assertContains($parents->id, $parentIds);
        $this->assertNotContains($teachers->id, $parentIds);
        $this->assertNotContains($foreignClassNotice->id, $parentIds);

        // Admin can create a teachers-audience announcement (validation).
        $adminToken = $this->createToken($admin);
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/announcements', [
                'title' => 'Staff meeting', 'content' => 'Friday 2pm',
                'audience' => 'teachers', 'is_published' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.audience', 'teachers')
            ->assertJsonPath('data.class_id', null);
    }

    // ------------------------------------------------------------------
    // Role gates both directions
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function role_gates_hold_in_both_directions(): void
    {
        // Unauthenticated: 401 (checked first — test headers persist
        // across calls within a test once withHeader() is used).
        $this->getJson('/api/v1/teacher/me')->assertStatus(401);

        [$teacherToken] = $this->makeTeacher();

        // Parent / school_admin / student denied on /teacher/*.
        foreach (['parent', 'school_admin', 'student', 'finance_officer'] as $role) {
            $token = $this->tokenFor($role);
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/teacher/me')->assertStatus(403);
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/teacher/dashboard')->assertStatus(403);
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/teacher/announcements')->assertStatus(403);
        }
        // Super admin bypasses role middleware but has no teacher
        // profile, so the portal still refuses (403).
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor('super_admin'))
            ->getJson('/api/v1/teacher/me')->assertStatus(403);

        // Teacher denied on admin + parent endpoints (sample across
        // results, students, fees/payments, documents, announcements).
        foreach ([
            '/api/v1/admin/results',
            '/api/v1/admin/students',
            '/api/v1/admin/announcements',
            '/api/v1/admin/invoices',
            '/api/v1/admin/payments',
            '/api/v1/admin/documents',
            '/api/v1/parent/results',
            '/api/v1/parent/announcements',
        ] as $path) {
            $this->withHeader('Authorization', 'Bearer ' . $teacherToken)
                ->getJson($path)->assertStatus(403);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeStudent(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'admission_number' => 'ADM-' . strtoupper(Str::random(8)),
            'first_name' => 'Test', 'last_name' => 'Child',
            'date_of_birth' => '2015-01-01', 'gender' => 'female',
            'status' => 'active',
        ], $attrs));
    }

    /** @return array{0: string, 1: Teacher, 2: User} */
    private function makeTeacher(): array
    {
        $user = User::factory()->create(['role' => 'teacher']);
        $teacher = Teacher::create(['user_id' => $user->id, 'status' => 'active']);

        return [$this->createToken($user), $teacher, $user];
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

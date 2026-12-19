<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Attendance;
use App\Models\ParentModel;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Portal domain A (attendance + results): idempotent bulk marking,
 * teacher class scoping, parent IDOR scoping, score/grade rules and
 * the publish gate (unpublished results never reach parents).
 */
class PortalAttendanceResultsTest extends TestCase
{
    // ------------------------------------------------------------------
    // Attendance marking
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_marks_attendance_and_remarking_upserts_idempotently(): void
    {
        $token = $this->tokenFor('school_admin');
        $class = SchoolClass::create(['name' => 'Primary 4']);
        $a = $this->makeStudent(['class_id' => $class->id]);
        $b = $this->makeStudent(['class_id' => $class->id]);
        $date = now()->subDay()->toDateString();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/attendance/mark', [
                'class_id' => $class->id, 'date' => $date,
                'records' => [
                    ['student_id' => $a->id, 'status' => 'present'],
                    ['student_id' => $b->id, 'status' => 'absent'],
                ],
            ])->assertOk();
        $this->assertDatabaseCount('attendance', 2);

        // Re-mark same class/date with a correction: still 2 rows.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/attendance/mark', [
                'class_id' => $class->id, 'date' => $date,
                'records' => [
                    ['student_id' => $a->id, 'status' => 'late'],
                    ['student_id' => $b->id, 'status' => 'present'],
                ],
            ])->assertOk();
        $this->assertDatabaseCount('attendance', 2);
        $this->assertSame('late', Attendance::where('student_id', $a->id)
            ->whereDate('date', $date)->value('status'));

        // Roster reflects the corrected statuses.
        $roster = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/admin/attendance/roster?class_id={$class->id}&date={$date}")
            ->assertOk();
        $statuses = collect($roster->json('data.students'))->pluck('status', 'student_id');
        $this->assertSame('late', $statuses[$a->id]);
        $this->assertSame('present', $statuses[$b->id]);

        // Admin list filter.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/admin/attendance?class_id={$class->id}&date={$date}")
            ->assertOk()->assertJsonPath('data.total', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function attendance_marking_validates_status_date_and_class_membership(): void
    {
        $token = $this->tokenFor('school_admin');
        $class = SchoolClass::create(['name' => 'Primary 4']);
        $otherClass = SchoolClass::create(['name' => 'Primary 5']);
        $outsider = $this->makeStudent(['class_id' => $otherClass->id]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/attendance/mark', [
                'class_id' => $class->id,
                'date' => now()->addDay()->toDateString(),
                'records' => [['student_id' => $outsider->id, 'status' => 'sleeping']],
            ])->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'records.0.status']);

        // Student from another class: whole batch rejected, nothing written.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/attendance/mark', [
                'class_id' => $class->id,
                'date' => now()->toDateString(),
                'records' => [['student_id' => $outsider->id, 'status' => 'present']],
            ])->assertStatus(422)->assertJsonValidationErrors(['records']);
        $this->assertDatabaseCount('attendance', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function teacher_marks_only_own_classes(): void
    {
        [$teacherToken, $teacher] = $this->makeTeacher();
        $ownClass = SchoolClass::create(['name' => 'JSS 2', 'teacher_id' => $teacher->id]);
        $subjectClass = SchoolClass::create(['name' => 'JSS 3']);
        Subject::create([
            'name' => 'Biology', 'class_id' => $subjectClass->id,
            'teacher_id' => $teacher->id,
        ]);
        $foreignClass = SchoolClass::create(['name' => 'SS 1']);
        $ownStudent = $this->makeStudent(['class_id' => $ownClass->id]);
        $subjectStudent = $this->makeStudent(['class_id' => $subjectClass->id]);
        $foreignStudent = $this->makeStudent(['class_id' => $foreignClass->id]);
        $date = now()->toDateString();

        $classes = $this->withHeader('Authorization', 'Bearer ' . $teacherToken)
            ->getJson('/api/v1/teacher/classes')->assertOk();
        $this->assertEqualsCanonicalizing(
            [$ownClass->id, $subjectClass->id],
            collect($classes->json('data'))->pluck('id')->all()
        );

        foreach ([[$ownClass, $ownStudent], [$subjectClass, $subjectStudent]] as [$class, $student]) {
            $this->withHeader('Authorization', 'Bearer ' . $teacherToken)
                ->postJson('/api/v1/teacher/attendance/mark', [
                    'class_id' => $class->id, 'date' => $date,
                    'records' => [['student_id' => $student->id, 'status' => 'present']],
                ])->assertOk();
        }

        $this->withHeader('Authorization', 'Bearer ' . $teacherToken)
            ->postJson('/api/v1/teacher/attendance/mark', [
                'class_id' => $foreignClass->id, 'date' => $date,
                'records' => [['student_id' => $foreignStudent->id, 'status' => 'present']],
            ])->assertStatus(403);
        $this->assertDatabaseMissing('attendance', ['student_id' => $foreignStudent->id]);

        // Teacher cannot use admin attendance endpoints.
        $this->withHeader('Authorization', 'Bearer ' . $teacherToken)
            ->getJson('/api/v1/admin/attendance')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_sees_only_own_childrens_attendance_with_summary(): void
    {
        [$parentToken, $child] = $this->makeParentWithChild();
        [, $otherChild] = $this->makeParentWithChild();

        foreach (['present', 'present', 'late', 'absent'] as $i => $status) {
            Attendance::create([
                'student_id' => $child->id,
                'date' => now()->subDays($i + 1)->toDateString(),
                'status' => $status,
            ]);
        }
        Attendance::create([
            'student_id' => $otherChild->id,
            'date' => now()->toDateString(), 'status' => 'present',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/attendance')->assertOk();
        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.student.id', $child->id)
            ->assertJsonPath('data.0.summary.total_marked', 4)
            ->assertJsonPath('data.0.summary.attendance_percentage', 75);

        // IDOR: another parent's child is a 404, not data.
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/attendance?student_id=' . $otherChild->id)
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Results
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function results_entry_validates_score_and_computes_grade_server_side(): void
    {
        $token = $this->tokenFor('school_admin');
        $student = $this->makeStudent();
        $subject = Subject::create(['name' => 'Mathematics']);
        $term = Term::where('is_current', true)->firstOrFail();

        $created = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/results', [
                'student_id' => $student->id, 'subject_id' => $subject->id,
                'term_id' => $term->id, 'score' => 35, 'max_score' => 50,
                'grade' => 'F', // client grade must be ignored
            ]);
        $created->assertCreated()
            ->assertJsonPath('data.grade', 'A') // 70%
            ->assertJsonPath('data.percentage', 70)
            ->assertJsonPath('data.published', false);

        // Re-entry upserts the same row.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/results', [
                'student_id' => $student->id, 'subject_id' => $subject->id,
                'term_id' => $term->id, 'score' => 20, 'max_score' => 50,
            ])->assertOk()->assertJsonPath('data.grade', 'E'); // 40%
        $this->assertDatabaseCount('results', 1);

        // Score above max and negative score rejected.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/results', [
                'student_id' => $student->id, 'subject_id' => $subject->id,
                'term_id' => $term->id, 'score' => 51, 'max_score' => 50,
            ])->assertStatus(422)->assertJsonValidationErrors(['score']);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/results', [
                'student_id' => $student->id, 'subject_id' => $subject->id,
                'term_id' => $term->id, 'score' => -1,
            ])->assertStatus(422)->assertJsonValidationErrors(['score']);

        // Bulk entry.
        $other = $this->makeStudent();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/results/bulk', [
                'subject_id' => $subject->id, 'term_id' => $term->id,
                'max_score' => 100,
                'entries' => [
                    ['student_id' => $student->id, 'score' => 80],
                    ['student_id' => $other->id, 'score' => 45],
                ],
            ])->assertOk();
        $this->assertDatabaseCount('results', 2);
        $this->assertDatabaseHas('results', ['student_id' => $other->id, 'grade' => 'D']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unpublished_results_never_leak_to_parents_and_publish_gate_works(): void
    {
        $adminToken = $this->tokenFor('school_admin');
        [$parentToken, $child] = $this->makeParentWithChild();
        [, $otherChild] = $this->makeParentWithChild();
        $subject = Subject::create(['name' => 'English']);
        $term = Term::where('is_current', true)->firstOrFail();

        $resultId = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/results', [
                'student_id' => $child->id, 'subject_id' => $subject->id,
                'term_id' => $term->id, 'score' => 88,
            ])->assertCreated()->json('data.id');

        // Unpublished: invisible to the parent.
        $before = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/results')->assertOk();
        $this->assertSame([], $before->json('data.0.results'));
        $before->assertJsonPath('data.0.summary.published_results', 0);

        // Publish: now visible, with summary average.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/results/' . $resultId . '/publish')
            ->assertOk()->assertJsonPath('data.published', true);

        $after = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/results')->assertOk();
        $after->assertJsonPath('data.0.results.0.score', 88)
            ->assertJsonPath('data.0.results.0.grade', 'A')
            ->assertJsonPath('data.0.summary.average_percentage', 88);

        // IDOR: other child is 404.
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/results?student_id=' . $otherChild->id)
            ->assertStatus(404);

        // Unpublish withdraws it again.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/results/' . $resultId . '/unpublish')
            ->assertOk()->assertJsonPath('data.published', false);
        $withdrawn = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/results')->assertOk();
        $this->assertSame([], $withdrawn->json('data.0.results'));

        // Bulk publish by term.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/results/publish', ['term_id' => $term->id])
            ->assertOk()->assertJsonPath('data.published_count', 1);
        $this->assertNotNull(Result::find($resultId)->published_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_child_detail_is_scoped_and_includes_class_teacher(): void
    {
        [, $teacher] = $this->makeTeacher();
        $class = SchoolClass::create(['name' => 'Primary 6', 'teacher_id' => $teacher->id]);
        [$parentToken, $child] = $this->makeParentWithChild(['class_id' => $class->id]);
        [, $otherChild] = $this->makeParentWithChild();

        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/children/' . $child->id)
            ->assertOk()
            ->assertJsonPath('data.class.name', 'Primary 6')
            ->assertJsonPath('data.form_teacher.id', $teacher->id);

        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/children/' . $otherChild->id)
            ->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function rbac_parent_and_student_cannot_reach_admin_or_teacher_endpoints(): void
    {
        [$parentToken] = $this->makeParentWithChild();
        $studentToken = $this->tokenFor('student');

        foreach ([$parentToken, $studentToken] as $token) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/results')->assertStatus(403);
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/attendance/mark', [])->assertStatus(403);
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/teacher/attendance/mark', [])->assertStatus(403);
        }

        // Student cannot use parent endpoints either.
        $this->withHeader('Authorization', 'Bearer ' . $studentToken)
            ->getJson('/api/v1/parent/results')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $studentToken)
            ->getJson('/api/v1/parent/attendance')->assertStatus(403);
    }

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

    /** @return array{0: string, 1: Student} parent token + child */
    private function makeParentWithChild(array $childAttrs = []): array
    {
        $user = User::factory()->create(['role' => 'parent']);
        $parent = ParentModel::create(['user_id' => $user->id]);
        $child = $this->makeStudent(array_merge(['parent_id' => $parent->id], $childAttrs));

        return [$this->createToken($user), $child];
    }

    /** @return array{0: string, 1: Teacher} */
    private function makeTeacher(): array
    {
        $user = User::factory()->create(['role' => 'teacher']);
        $teacher = Teacher::create(['user_id' => $user->id, 'status' => 'active']);

        return [$this->createToken($user), $teacher];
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

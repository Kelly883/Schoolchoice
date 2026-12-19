<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\AcademicSession;
use App\Models\Attendance;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Portal domain A (people/structure): students, teachers, classes,
 * subjects, academic sessions/terms — CRUD, validation, delete
 * guards, exactly-one-current, RBAC.
 */
class PortalPeopleTest extends TestCase
{
    // ------------------------------------------------------------------
    // Students
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_creates_searches_filters_and_updates_student(): void
    {
        $token = $this->tokenFor('school_admin');
        $class = SchoolClass::create(['name' => 'Primary 4', 'section' => 'A']);
        $parent = ParentModel::create(['phone' => '08030000000']);

        $created = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/students', [
                'first_name' => 'Adaeze',
                'last_name' => 'Okafor',
                'date_of_birth' => '2016-03-02',
                'gender' => 'female',
                'class_id' => $class->id,
                'parent_id' => $parent->id,
            ]);
        $created->assertCreated()
            ->assertJsonPath('data.name', 'Adaeze Okafor')
            ->assertJsonPath('data.class.name', 'Primary 4')
            ->assertJsonPath('data.status', 'active');
        $this->assertNotEmpty($created->json('data.admission_number'));
        $studentId = $created->json('data.id');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/students?search=adaeze&class_id=' . $class->id)
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $studentId);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/students?search=nobody')
            ->assertOk()
            ->assertJsonPath('data.total', 0);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/admin/students/' . $studentId, ['status' => 'withdrawn'])
            ->assertOk()
            ->assertJsonPath('data.status', 'withdrawn');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_validation_rejects_bad_input_and_duplicate_admission_number(): void
    {
        $token = $this->tokenFor('super_admin');
        Student::create([
            'admission_number' => 'ADM-TAKEN',
            'first_name' => 'Existing', 'last_name' => 'Child',
            'date_of_birth' => '2015-01-01', 'gender' => 'male',
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/students', [
                'admission_number' => 'ADM-TAKEN',
                'first_name' => 'New', 'last_name' => 'Child',
                'date_of_birth' => '2999-01-01', 'gender' => 'unknown',
                'class_id' => 999999, 'parent_id' => 999999,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['admission_number', 'date_of_birth', 'gender', 'class_id', 'parent_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_delete_is_guarded_by_dependents(): void
    {
        $token = $this->tokenFor('school_admin');
        $withInvoice = $this->makeStudent();
        Invoice::create([
            'student_id' => $withInvoice->id, 'amount' => 1000,
            'status' => 'pending', 'generated_at' => now(), 'paid_amount' => 0,
        ]);
        $withAttendance = $this->makeStudent();
        Attendance::create([
            'student_id' => $withAttendance->id,
            'date' => now()->toDateString(), 'status' => 'present',
        ]);
        $clean = $this->makeStudent();

        foreach ([$withInvoice, $withAttendance] as $student) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->deleteJson('/api/v1/admin/students/' . $student->id)
                ->assertStatus(422);
            $this->assertDatabaseHas('students', ['id' => $student->id]);
        }

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/students/' . $clean->id)
            ->assertOk();
        $this->assertDatabaseMissing('students', ['id' => $clean->id]);
    }

    // ------------------------------------------------------------------
    // Teachers
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_creates_updates_and_guards_teacher_delete(): void
    {
        $token = $this->tokenFor('school_admin');
        $subject = Subject::create(['name' => 'Mathematics', 'code' => 'MTH']);

        $created = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/teachers', [
                'name' => 'Chidi Eze',
                'email' => 'chidi.eze@example.test',
                'subject_id' => $subject->id,
                'qualification' => 'B.Ed',
            ]);
        $created->assertCreated()
            ->assertJsonPath('data.name', 'Chidi Eze')
            ->assertJsonPath('data.subject.name', 'Mathematics');
        $teacherId = $created->json('data.id');
        $this->assertDatabaseHas('users', [
            'email' => 'chidi.eze@example.test', 'role' => 'teacher',
        ]);

        // Duplicate email rejected.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/teachers', [
                'name' => 'Copy', 'email' => 'chidi.eze@example.test',
            ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/admin/teachers/' . $teacherId, [
                'name' => 'Chidi Eze-Okonkwo', 'status' => 'on_leave',
            ])->assertOk()
            ->assertJsonPath('data.name', 'Chidi Eze-Okonkwo')
            ->assertJsonPath('data.status', 'on_leave');

        // Form-teacher assignment blocks deletion.
        $class = SchoolClass::create(['name' => 'JSS 1', 'teacher_id' => $teacherId]);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/teachers/' . $teacherId)
            ->assertStatus(422);

        $class->update(['teacher_id' => null]);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/teachers/' . $teacherId)
            ->assertOk();
        $this->assertDatabaseMissing('teachers', ['id' => $teacherId]);
    }

    // ------------------------------------------------------------------
    // Classes & subjects
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function class_and_subject_crud_with_delete_guards(): void
    {
        $token = $this->tokenFor('school_admin');

        $classId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/classes', ['name' => 'Primary 5', 'section' => 'B'])
            ->assertCreated()->json('data.id');

        $subjectId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/subjects', [
                'name' => 'English', 'code' => 'ENG', 'class_id' => $classId,
            ])->assertCreated()
            ->assertJsonPath('data.class.name', 'Primary 5')
            ->json('data.id');

        // Class with a subject cannot be deleted.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/classes/' . $classId)
            ->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/admin/subjects/' . $subjectId, ['code' => 'ENG101'])
            ->assertOk()->assertJsonPath('data.code', 'ENG101');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/subjects/' . $subjectId)->assertOk();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/classes/' . $classId)->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/classes', ['teacher_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'teacher_id']);
    }

    // ------------------------------------------------------------------
    // Sessions & terms: exactly one current
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function exactly_one_current_session_and_term_is_enforced(): void
    {
        $token = $this->tokenFor('super_admin');
        // Seeder already created a current session + First Term.
        $this->assertSame(1, AcademicSession::where('is_current', true)->count());
        $this->assertSame(1, Term::where('is_current', true)->count());

        $newSessionId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/academic-sessions', [
                'name' => '2026/2027',
                'start_date' => '2026-09-01', 'end_date' => '2027-07-31',
                'is_current' => true,
            ])->assertCreated()->json('data.id');

        $this->assertSame(1, AcademicSession::where('is_current', true)->count());
        $this->assertSame($newSessionId, AcademicSession::where('is_current', true)->value('id'));

        $newTermId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/terms', [
                'academic_session_id' => $newSessionId,
                'name' => 'First Term',
                'start_date' => '2026-09-01', 'end_date' => '2026-12-15',
            ])->assertCreated()->json('data.id');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/terms/' . $newTermId . '/set-current')
            ->assertOk()->assertJsonPath('data.is_current', true);
        $this->assertSame(1, Term::where('is_current', true)->count());
        $this->assertSame($newTermId, Term::where('is_current', true)->value('id'));

        // Current session/term cannot be deleted.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/academic-sessions/' . $newSessionId)
            ->assertStatus(422);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/v1/admin/terms/' . $newTermId)
            ->assertStatus(422);

        // Bad date range rejected.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/terms', [
                'academic_session_id' => $newSessionId, 'name' => 'Broken',
                'start_date' => '2027-01-10', 'end_date' => '2027-01-01',
            ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);
    }

    // ------------------------------------------------------------------
    // RBAC
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function non_admin_roles_cannot_use_people_admin_endpoints(): void
    {
        $this->getJson('/api/v1/admin/students')->assertStatus(401);

        foreach (['parent', 'student', 'teacher', 'finance_officer'] as $role) {
            $token = $this->tokenFor($role);
            foreach (['students', 'teachers', 'classes', 'subjects', 'academic-sessions', 'terms'] as $resource) {
                $this->withHeader('Authorization', 'Bearer ' . $token)
                    ->getJson('/api/v1/admin/' . $resource)
                    ->assertStatus(403);
            }
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/students', [
                    'first_name' => 'X', 'last_name' => 'Y',
                    'date_of_birth' => '2016-01-01', 'gender' => 'male',
                ])->assertStatus(403);
        }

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

    private function tokenFor(string $role): string
    {
        $user = User::factory()->create(['role' => $role]);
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

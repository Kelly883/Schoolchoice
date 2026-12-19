<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Application;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortalDashboardSettingsTest extends TestCase
{
    private int $counter = 0;

    private function makeUser(string $role): array
    {
        $this->counter++;
        $user = User::create([
            'name' => 'User ' . $this->counter,
            'email' => $role . $this->counter . '@example.com',
            'password' => Hash::make('password123'),
            'role' => $role,
            'email_verified_at' => now(),
        ]);
        $token = Str::random(64);
        Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(480),
        ]);

        return [$user, $token];
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function makeStudent(?int $parentId = null, ?int $classId = null, string $status = 'active'): Student
    {
        $this->counter++;

        return Student::create([
            'admission_number' => 'ADM-' . $this->counter,
            'first_name' => 'Child' . $this->counter,
            'last_name' => 'Test',
            'date_of_birth' => '2015-01-01',
            'gender' => 'female',
            'class_id' => $classId,
            'parent_id' => $parentId,
            'status' => $status,
        ]);
    }

    private function makeParentWithChild(?int $classId = null): array
    {
        [$user, $token] = $this->makeUser('parent');
        $parent = ParentModel::create(['user_id' => $user->id, 'phone' => '08000000000']);
        $child = $this->makeStudent($parent->id, $classId);

        return [$user, $token, $parent, $child];
    }

    // ---- Admin dashboard -------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_dashboard_metrics_match_seeded_data(): void
    {
        [, $token] = $this->makeUser('school_admin');
        [$payer] = $this->makeUser('parent');

        $class = SchoolClass::create(['name' => 'Primary 1', 'section' => 'A']);
        $s1 = $this->makeStudent(null, $class->id);
        $s2 = $this->makeStudent(null, $class->id);
        $this->makeStudent(null, $class->id, 'graduated');

        foreach (['pending', 'pending', 'approved'] as $i => $status) {
            Application::create([
                'applicant_name' => 'Applicant ' . $i,
                'applicant_email' => 'a' . $i . '@example.com',
                'applicant_phone' => '0800',
                'child_name' => 'Kid ' . $i,
                'child_dob' => '2016-01-01',
                'child_gender' => 'male',
                'status' => $status,
                'application_number' => 'APP-' . $i,
            ]);
        }

        Invoice::create(['student_id' => $s1->id, 'amount' => 100000, 'paid_amount' => 40000, 'status' => 'partial']);
        Invoice::create(['student_id' => $s2->id, 'amount' => 50000, 'paid_amount' => 0, 'status' => 'pending']);
        Invoice::create(['student_id' => $s2->id, 'amount' => 20000, 'paid_amount' => 20000, 'status' => 'paid']);

        Payment::create(['user_id' => $payer->id, 'amount' => 40000, 'gateway' => 'paystack', 'status' => 'successful']);
        Payment::create(['user_id' => $payer->id, 'amount' => 9999, 'gateway' => 'paystack', 'status' => 'pending']);
        Payment::create(['user_id' => $payer->id, 'amount' => 20000, 'gateway' => 'flutterwave', 'status' => 'successful']);

        Attendance::create(['student_id' => $s1->id, 'class_id' => $class->id, 'date' => now()->toDateString(), 'status' => 'present']);
        Attendance::create(['student_id' => $s2->id, 'class_id' => $class->id, 'date' => now()->toDateString(), 'status' => 'absent']);

        $response = $this->auth($token)->getJson('/api/v1/admin/dashboard');

        $response->assertOk()
            ->assertJsonPath('data.total_students', 3)
            ->assertJsonPath('data.active_students', 2)
            ->assertJsonPath('data.pending_applications', 2)
            ->assertJsonPath('data.fees_collected', '60000.00')
            ->assertJsonPath('data.outstanding_fees', '110000.00')
            ->assertJsonPath('data.attendance_today.present', 1)
            ->assertJsonPath('data.attendance_today.absent', 1)
            ->assertJsonPath('data.attendance_today.total_marked', 2)
            ->assertJsonPath('data.attendance_today.percentage_present', 50);
        $this->assertCount(2, $response->json('data.recent_applications'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_dashboard_attendance_is_honest_when_nothing_marked(): void
    {
        [, $token] = $this->makeUser('super_admin');

        $this->auth($token)->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.attendance_today.total_marked', 0)
            ->assertJsonPath('data.attendance_today.percentage_present', null)
            ->assertJsonPath('data.fees_collected', '0.00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_dashboard_denied_for_parent_and_finance_officer(): void
    {
        [, $parentToken] = $this->makeUser('parent');
        [, $financeToken] = $this->makeUser('finance_officer');

        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
        $this->auth($parentToken)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->auth($financeToken)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    // ---- Parent dashboard ------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_dashboard_is_scoped_to_own_children(): void
    {
        $class = SchoolClass::create(['name' => 'Primary 2', 'section' => 'B']);
        [, $token, , $child] = $this->makeParentWithChild($class->id);
        [, , , $otherChild] = $this->makeParentWithChild($class->id);

        Invoice::create(['student_id' => $child->id, 'amount' => 30000, 'paid_amount' => 10000, 'status' => 'partial']);
        Invoice::create(['student_id' => $otherChild->id, 'amount' => 77777, 'paid_amount' => 0, 'status' => 'pending']);

        Announcement::create(['title' => 'For parents', 'content' => 'Hi', 'audience' => 'parents', 'is_published' => true, 'published_at' => now()->subHour()]);
        Announcement::create(['title' => 'For teachers', 'content' => 'Secret', 'audience' => 'teachers', 'is_published' => true, 'published_at' => now()->subHour()]);
        Announcement::create(['title' => 'Draft', 'content' => 'Nope', 'audience' => 'all', 'is_published' => false, 'published_at' => now()->subHour()]);
        Announcement::create(['title' => 'Expired', 'content' => 'Old', 'audience' => 'all', 'is_published' => true, 'published_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);
        Announcement::create(['title' => 'For my class', 'content' => 'Class news', 'audience' => 'class', 'class_id' => $class->id, 'is_published' => true, 'published_at' => now()->subMinutes(30)]);
        $otherClass = SchoolClass::create(['name' => 'Primary 3', 'section' => 'A']);
        Announcement::create(['title' => 'For other class', 'content' => 'Nope', 'audience' => 'class', 'class_id' => $otherClass->id, 'is_published' => true, 'published_at' => now()->subMinutes(20)]);

        $subject = Subject::create(['name' => 'Maths']);
        Result::create(['student_id' => $child->id, 'subject_id' => $subject->id, 'score' => 88, 'grade' => 'A', 'published_at' => now()->subDay()]);
        Result::create(['student_id' => $child->id, 'subject_id' => $subject->id, 'score' => 10, 'grade' => 'F', 'published_at' => null]);
        Result::create(['student_id' => $otherChild->id, 'subject_id' => $subject->id, 'score' => 99, 'grade' => 'A', 'published_at' => now()->subDay()]);

        $response = $this->auth($token)->getJson('/api/v1/parent/dashboard');

        $response->assertOk()
            ->assertJsonPath('data.children_count', 1)
            ->assertJsonPath('data.children.0.id', $child->id)
            ->assertJsonPath('data.children.0.class_name', 'Primary 2 B')
            ->assertJsonPath('data.outstanding_balance', '20000.00')
            ->assertJsonPath('data.unpaid_invoices_count', 1);

        $titles = collect($response->json('data.announcements'))->pluck('title');
        $this->assertSame(['For my class', 'For parents'], $titles->all());

        $results = $response->json('data.recent_results');
        $this->assertCount(1, $results);
        $this->assertSame('Maths', $results[0]['subject_name']);
        $this->assertSame($child->id, $results[0]['student_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_dashboard_denied_for_admin(): void
    {
        [, $token] = $this->makeUser('school_admin');
        $this->auth($token)->getJson('/api/v1/parent/dashboard')->assertForbidden();
    }

    // ---- School settings -------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function school_settings_public_read_and_admin_update(): void
    {
        $this->getJson('/api/v1/settings/school')
            ->assertOk()
            ->assertJsonPath('data.school_name', 'SchoolName');

        [, $adminToken] = $this->makeUser('school_admin');
        [, $parentToken] = $this->makeUser('parent');

        $this->auth($parentToken)->putJson('/api/v1/admin/settings/school', [
            'school_name' => 'Hacked Academy',
        ])->assertForbidden();

        $this->auth($adminToken)->putJson('/api/v1/admin/settings/school', [
            'school_name' => 'Sunrise Academy',
            'contact_email' => 'office@sunrise.example',
            'contact_phone' => '08031234567',
            'address' => '1 School Road, Lagos',
        ])->assertOk()->assertJsonPath('data.school_name', 'Sunrise Academy');

        $this->getJson('/api/v1/settings/school')
            ->assertOk()
            ->assertJsonPath('data.school_name', 'Sunrise Academy')
            ->assertJsonPath('data.contact_email', 'office@sunrise.example')
            ->assertJsonPath('data.contact_phone', '08031234567')
            ->assertJsonPath('data.address', '1 School Road, Lagos');

        $this->auth($adminToken)->putJson('/api/v1/admin/settings/school', [
            'school_name' => '',
            'contact_email' => 'not-an-email',
        ])->assertUnprocessable();
    }

    // ---- Audit logs ------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function audit_logs_list_filter_and_rbac(): void
    {
        [$admin, $adminToken] = $this->makeUser('school_admin');
        [, $financeToken] = $this->makeUser('finance_officer');
        [, $parentToken] = $this->makeUser('parent');

        AuditLog::create(['user_id' => $admin->id, 'action' => 'post.api.v1.payments', 'ip_address' => '127.0.0.1']);
        AuditLog::create(['user_id' => null, 'action' => 'post.api.v1.auth.login', 'ip_address' => '127.0.0.2']);

        $this->auth($financeToken)->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->auth($parentToken)->getJson('/api/v1/admin/audit-logs')->assertForbidden();

        $response = $this->auth($adminToken)->getJson('/api/v1/admin/audit-logs');
        $response->assertOk()->assertJsonPath('data.total', 2);
        $this->assertSame($admin->email, collect($response->json('data.data'))
            ->firstWhere('action', 'post.api.v1.payments')['user']['email']);

        $this->auth($adminToken)->getJson('/api/v1/admin/audit-logs?action=login')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.action', 'post.api.v1.auth.login');

        $this->auth($adminToken)->getJson('/api/v1/admin/audit-logs?user_id=' . $admin->id)
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->auth($adminToken)->getJson('/api/v1/admin/audit-logs?per_page=1&page=2')
            ->assertOk()->assertJsonPath('data.per_page', 1)
            ->assertJsonPath('data.current_page', 2);
    }

    // ---- Timetable -------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function timetable_admin_crud_and_overlap_rejected(): void
    {
        [, $adminToken] = $this->makeUser('school_admin');
        [, $parentToken] = $this->makeUser('parent');
        $class = SchoolClass::create(['name' => 'JSS 1']);
        $subject = Subject::create(['name' => 'English']);

        $payload = [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '08:40',
            'room' => 'Room 4',
        ];

        $this->auth($parentToken)->postJson('/api/v1/admin/timetable', $payload)->assertForbidden();

        $created = $this->auth($adminToken)->postJson('/api/v1/admin/timetable', $payload);
        $created->assertCreated()
            ->assertJsonPath('data.subject_name', 'English')
            ->assertJsonPath('data.start_time', '08:00');
        $id = $created->json('data.id');

        // Overlapping lesson for the same class/day is rejected.
        $this->auth($adminToken)->postJson('/api/v1/admin/timetable', array_merge($payload, [
            'start_time' => '08:20', 'end_time' => '09:00',
        ]))->assertUnprocessable();

        // End before start is rejected.
        $this->auth($adminToken)->postJson('/api/v1/admin/timetable', array_merge($payload, [
            'day_of_week' => 2, 'start_time' => '09:00', 'end_time' => '08:00',
        ]))->assertUnprocessable();

        $this->auth($adminToken)->putJson('/api/v1/admin/timetable/' . $id, array_merge($payload, [
            'room' => 'Room 9',
        ]))->assertOk()->assertJsonPath('data.room', 'Room 9');

        $list = $this->auth($adminToken)->getJson('/api/v1/admin/timetable?class_id=' . $class->id);
        $list->assertOk();
        $this->assertCount(1, $list->json('data.entries'));
        $this->assertNotEmpty($list->json('data.classes'));
        $this->assertNotEmpty($list->json('data.subjects'));

        $this->auth($adminToken)->deleteJson('/api/v1/admin/timetable/' . $id)->assertOk();
        $this->assertDatabaseMissing('timetable_entries', ['id' => $id]);
        $this->auth($adminToken)->deleteJson('/api/v1/admin/timetable/' . $id)->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_timetable_only_own_child_class(): void
    {
        $ownClass = SchoolClass::create(['name' => 'Primary 3']);
        $otherClass = SchoolClass::create(['name' => 'Primary 4']);
        $subject = Subject::create(['name' => 'Science']);
        [, $token] = $this->makeParentWithChild($ownClass->id);

        foreach ([$ownClass, $otherClass] as $class) {
            TimetableEntry::create([
                'class_id' => $class->id,
                'subject_id' => $subject->id,
                'day_of_week' => 3,
                'start_time' => '10:00',
                'end_time' => '10:40',
            ]);
        }

        $response = $this->auth($token)->getJson('/api/v1/parent/timetable');
        $response->assertOk();
        $entries = $response->json('data.entries');
        $this->assertCount(1, $entries);
        $this->assertSame($ownClass->id, $entries[0]['class_id']);

        // IDOR: explicitly asking for another class is refused.
        $this->auth($token)->getJson('/api/v1/parent/timetable?class_id=' . $otherClass->id)
            ->assertForbidden();

        $this->auth($token)->getJson('/api/v1/parent/timetable?class_id=' . $ownClass->id)
            ->assertOk();
    }

    // ---- Parent profile + password ---------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_can_update_profile(): void
    {
        [$user, $token] = $this->makeParentWithChild();

        $this->auth($token)->getJson('/api/v1/auth/profile')
            ->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.phone', '08000000000');

        $this->auth($token)->patchJson('/api/v1/auth/profile', [
            'name' => 'New Name',
            'phone' => '08099999999',
            'address' => '2 Home Street',
            'occupation' => 'Trader',
        ])->assertOk()
            ->assertJsonPath('data.name', 'New Name')
            ->assertJsonPath('data.phone', '08099999999')
            ->assertJsonPath('data.address', '2 Home Street');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'New Name']);
        $this->assertDatabaseHas('parents', ['user_id' => $user->id, 'phone' => '08099999999']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function password_change_requires_current_and_revokes_other_sessions(): void
    {
        [$user, $token] = $this->makeParentWithChild();

        // A second session for the same user.
        $otherToken = Str::random(64);
        Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $otherToken),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Other device',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(480),
        ]);

        $this->auth($token)->postJson('/api/v1/auth/password/change', [
            'current_password' => 'wrong-password',
            'password' => 'newpassword456',
            'password_confirmation' => 'newpassword456',
        ])->assertUnprocessable();
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));

        $this->auth($token)->postJson('/api/v1/auth/password/change', [
            'current_password' => 'password123',
            'password' => 'newpassword456',
            'password_confirmation' => 'newpassword456',
        ])->assertOk();

        $this->assertTrue(Hash::check('newpassword456', $user->fresh()->password));

        // Current session survives; the other session is revoked.
        $this->auth($token)->getJson('/api/v1/auth/profile')->assertOk();
        $this->auth($otherToken)->getJson('/api/v1/auth/profile')->assertUnauthorized();
    }
}

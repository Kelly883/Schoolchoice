<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\Application;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PRD gap chunk 2 (admin UI completion): admin parents directory,
 * scoped class-options for admissions officers, role-scoped reports
 * with CSV, officer provisioning, admin calendar. Subjects and
 * sessions/terms CRUD pre-existed; their guards are re-asserted here
 * because the new dedicated pages depend on them.
 */
class AdminCompletionTest extends TestCase
{
    private int $seq = 0;

    // ------------------------------------------------------------- parents

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_can_list_search_and_view_parents_with_children(): void
    {
        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '08030000001');
        $other = $this->makeParent('Bello Musa', 'bello@example.com', '08030000002');
        $class = SchoolClass::first();
        $this->makeStudent($parent, $class, 'Chiamaka', 'Obi');
        $this->makeStudent($parent, $class, 'Emeka', 'Obi');
        $this->makeStudent($other, $class, 'Fatima', 'Musa');

        $list = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/parents')->assertOk();
        $this->assertSame(2, $list->json('data.total'));
        $adaeze = collect($list->json('data.data'))->firstWhere('email', 'adaeze@example.com');
        $this->assertSame(2, $adaeze['children_count']);
        $this->assertSame('active', $adaeze['user_status']);
        $this->assertNotSame($adaeze['id'], $adaeze['user_id']);

        // Search hits name, email and phone, case-insensitively.
        foreach (['ADAEZE', 'bello@', '08030000002'] as $term) {
            $found = $this->withHeader('Authorization', 'Bearer ' . $admin)
                ->getJson('/api/v1/admin/parents?search=' . urlencode($term))->assertOk();
            $this->assertSame(1, $found->json('data.total'), "search {$term}");
        }

        $detail = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/parents/' . $parent->id)->assertOk();
        $this->assertCount(2, $detail->json('data.children'));
        $this->assertSame($class->name, $detail->json('data.children.0.class.name'));

        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/parents/999999')->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_can_update_parent_contact_and_disable_account(): void
    {
        $admin = $this->tokenFor($this->makeUser('super_admin'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '08030000001');

        $updated = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->patchJson('/api/v1/admin/parents/' . $parent->id, [
                'name' => 'Adaeze Obi-Nwosu',
                'phone' => '08039999999',
                'occupation' => 'Trader',
            ])->assertOk();
        $this->assertSame('Adaeze Obi-Nwosu', $updated->json('data.name'));
        $this->assertSame('08039999999', $updated->json('data.phone'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'parent.updated', 'model_id' => $parent->id,
        ]);

        // Disable/enable via the existing user endpoints, then the
        // directory reflects and filters by the account status.
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/users/' . $parent->user_id . '/disable')->assertOk();
        $disabled = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/parents?status=disabled')->assertOk();
        $this->assertSame(1, $disabled->json('data.total'));
        $this->assertSame('disabled', $disabled->json('data.data.0.user_status'));

        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/users/' . $parent->user_id . '/enable')->assertOk();
        $this->assertSame('active', $parent->user->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function officers_and_parents_cannot_access_parent_directory(): void
    {
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '0803');
        foreach (['admissions_officer', 'finance_officer', 'teacher'] as $role) {
            $token = $this->tokenFor($this->makeUser($role));
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/parents')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/parents/' . $parent->id)->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->patchJson('/api/v1/admin/parents/' . $parent->id, ['phone' => '1'])
                ->assertForbidden();
        }
        $parentToken = $this->tokenFor($parent->user);
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/admin/parents')->assertForbidden();
        $this->flushHeaders();
        $this->getJson('/api/v1/admin/parents')->assertUnauthorized();
    }

    // -------------------------------------------------------- class options

    #[\PHPUnit\Framework\Attributes\Test]
    public function admissions_officer_can_read_scoped_class_options_but_not_admin_classes(): void
    {
        $token = $this->tokenFor($this->makeUser('admissions_officer'));

        $options = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/class-options')->assertOk();
        $this->assertNotEmpty($options->json('data'));
        $first = $options->json('data.0');
        $this->assertArrayHasKey('students_count', $first);
        // Scoped shape: no teacher contact details.
        $this->assertArrayNotHasKey('teacher', $first);
        $this->assertArrayNotHasKey('teacher_id', $first);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/classes')->assertForbidden();

        $finance = $this->tokenFor($this->makeUser('finance_officer'));
        $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/class-options')->assertForbidden();

        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/class-options')->assertOk();
    }

    // -------------------------------------------------------------- reports

    #[\PHPUnit\Framework\Attributes\Test]
    public function enrollment_report_aggregates_students_by_status_class_and_gender(): void
    {
        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '0803');
        $classA = SchoolClass::orderBy('id')->first();
        $classB = SchoolClass::orderBy('id')->skip(1)->first();
        $this->makeStudent($parent, $classA, 'A', 'One', 'active', 'female');
        $this->makeStudent($parent, $classA, 'B', 'Two', 'active', 'male');
        $this->makeStudent($parent, $classB, 'C', 'Three', 'active', 'female');
        $this->makeStudent($parent, $classB, 'D', 'Four', 'graduated', 'male');
        $this->makeStudent($parent, null, 'E', 'Five', 'active', 'female');

        $report = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/reports/enrollment')->assertOk();
        $this->assertSame(5, $report->json('data.total_students'));
        $this->assertSame(4, $report->json('data.active_students'));
        $this->assertSame(1, $report->json('data.by_status.graduated'));
        $this->assertSame(0, $report->json('data.by_status.withdrawn'));
        $this->assertSame(3, $report->json('data.active_by_gender.female'));
        $this->assertSame(1, $report->json('data.unassigned_active_students'));
        $rowA = collect($report->json('data.by_class'))->firstWhere('class_id', $classA->id);
        $this->assertSame(2, $rowA['active_students']);
        $rowB = collect($report->json('data.by_class'))->firstWhere('class_id', $classB->id);
        $this->assertSame(1, $rowB['active_students']);
        $this->assertSame(2, $rowB['total_students']);

        $csv = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->get('/api/v1/admin/reports/enrollment?format=csv')->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('class,active_students,total_students', $csv->streamedContent());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function fees_report_aggregates_invoices_overdue_and_payments(): void
    {
        $finance = $this->tokenFor($this->makeUser('finance_officer'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '0803');
        $student = $this->makeStudent($parent, SchoolClass::first(), 'A', 'One');

        Invoice::create(['student_id' => $student->id, 'amount' => '100000.00',
            'paid_amount' => '100000.00', 'status' => 'paid',
            'due_date' => now()->subDays(10)->toDateString()]);
        Invoice::create(['student_id' => $student->id, 'amount' => '50000.00',
            'paid_amount' => '20000.00', 'status' => 'partial',
            'due_date' => now()->subDays(5)->toDateString()]);
        Invoice::create(['student_id' => $student->id, 'amount' => '30000.00',
            'paid_amount' => '0.00', 'status' => 'pending',
            'due_date' => now()->addDays(5)->toDateString()]);
        Payment::create(['user_id' => $parent->user_id, 'amount' => '100000.00',
            'status' => 'successful', 'gateway' => 'paystack',
            'gateway_reference' => 'ref-1', 'refunded_amount' => '10000.00']);
        Payment::create(['user_id' => $parent->user_id, 'amount' => '999.00',
            'status' => 'failed', 'gateway' => 'paystack',
            'gateway_reference' => 'ref-2']);

        $report = $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/reports/fees')->assertOk();
        $this->assertSame(3, $report->json('data.invoice_count'));
        $this->assertSame('180000.00', $report->json('data.total_billed'));
        $this->assertSame('120000.00', $report->json('data.total_collected'));
        $this->assertSame('60000.00', $report->json('data.total_outstanding'));
        $this->assertEquals(66.7, $report->json('data.collection_rate_percent'));
        $this->assertSame(1, $report->json('data.overdue.invoice_count'));
        $this->assertSame('30000.00', $report->json('data.overdue.outstanding'));
        $this->assertSame(1, $report->json('data.successful_payments.payment_count'));
        $this->assertSame('90000.00', $report->json('data.successful_payments.net'));

        // Date range that excludes everything zeroes the report.
        $empty = $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/reports/fees?from=2020-01-01&to=2020-12-31')->assertOk();
        $this->assertSame(0, $empty->json('data.invoice_count'));
        $this->assertNull($empty->json('data.collection_rate_percent'));

        $csv = $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->get('/api/v1/admin/reports/fees?format=csv')->assertOk();
        $this->assertStringContainsString('TOTAL,3,180000.00,120000.00,60000.00', $csv->streamedContent());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function attendance_and_admissions_reports_aggregate_real_rows(): void
    {
        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '0803');
        $class = SchoolClass::first();
        $term = Term::where('is_current', true)->first();
        $student = $this->makeStudent($parent, $class, 'A', 'One');
        foreach (['present', 'present', 'late', 'absent'] as $i => $status) {
            Attendance::create([
                'student_id' => $student->id, 'class_id' => $class->id,
                'term_id' => $term->id, 'status' => $status,
                'date' => now()->subDays($i)->toDateString(),
            ]);
        }

        $attendance = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/reports/attendance?term_id=' . $term->id)->assertOk();
        $this->assertSame(4, $attendance->json('data.total_marked'));
        $this->assertSame(2, $attendance->json('data.by_status.present'));
        $this->assertEquals(75.0, $attendance->json('data.attendance_percentage'));
        $this->assertEquals(75.0, $attendance->json('data.by_class.0.attendance_percentage'));

        foreach (['pending', 'pending', 'approved', 'enrolled', 'rejected'] as $i => $status) {
            Application::create([
                'applicant_name' => 'Applicant ' . $i,
                'applicant_email' => "applicant{$i}@example.com", 'applicant_phone' => '08030000000',
                'child_name' => 'Child ' . $i, 'child_dob' => '2016-01-01', 'child_gender' => 'female',
                'desired_class_id' => $class->id,
                'status' => $status,
                'application_number' => 'APP-TEST-' . $i,
                'submitted_at' => now(),
            ]);
        }
        $admissions = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/reports/admissions')->assertOk();
        $this->assertSame(5, $admissions->json('data.total_applications'));
        $this->assertSame(2, $admissions->json('data.funnel.pending'));
        $this->assertSame(0, $admissions->json('data.funnel.waitlisted'));
        $this->assertEquals(20.0, $admissions->json('data.conversion_rate_percent'));
        $this->assertSame(5, $admissions->json('data.by_desired_class.0.applications'));
        $this->assertSame(1, $admissions->json('data.by_desired_class.0.enrolled'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reports_are_role_scoped(): void
    {
        $admissions = $this->tokenFor($this->makeUser('admissions_officer'));
        $finance = $this->tokenFor($this->makeUser('finance_officer'));
        $teacher = $this->tokenFor($this->makeUser('teacher'));

        // Admissions officer: enrollment + funnel only.
        $this->withHeader('Authorization', 'Bearer ' . $admissions)
            ->getJson('/api/v1/admin/reports/enrollment')->assertOk();
        $this->withHeader('Authorization', 'Bearer ' . $admissions)
            ->getJson('/api/v1/admin/reports/admissions')->assertOk();
        $this->withHeader('Authorization', 'Bearer ' . $admissions)
            ->getJson('/api/v1/admin/reports/fees')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer ' . $admissions)
            ->getJson('/api/v1/admin/reports/attendance')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer ' . $admissions)
            ->get('/api/v1/admin/reports/fees?format=csv')->assertForbidden();

        // Finance officer: fees only.
        $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/reports/fees')->assertOk();
        $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/reports/enrollment')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/reports/admissions')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer ' . $finance)
            ->getJson('/api/v1/admin/reports/attendance')->assertForbidden();

        $this->withHeader('Authorization', 'Bearer ' . $teacher)
            ->getJson('/api/v1/admin/reports/fees')->assertForbidden();
        $this->flushHeaders();
        $this->getJson('/api/v1/admin/reports/fees')->assertUnauthorized();
    }

    // -------------------------------------------------------------- officers

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_can_provision_officer_via_setup_emails_and_audit(): void
    {
        Mail::fake();
        $admin = $this->tokenFor($this->makeUser('school_admin'));

        $created = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/officers', [
                'name' => 'Ngozi Finance',
                'email' => 'Ngozi@Example.com',
                'role' => 'finance_officer',
            ])->assertCreated();
        $this->assertSame('ngozi@example.com', $created->json('data.email'));
        $this->assertSame('finance_officer', $created->json('data.role'));
        $this->assertFalse($created->json('data.email_verified'));

        Mail::assertQueued(VerifyEmailMail::class);
        Mail::assertQueued(ResetPasswordMail::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'officer.created']);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'ngozi@example.com']);
        $this->assertDatabaseHas('email_verification_tokens', ['email' => 'ngozi@example.com']);

        // Unverified + unknown password: cannot log in yet.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'ngozi@example.com', 'password' => 'whatever12345',
        ])->assertStatus(401);

        $list = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson('/api/v1/admin/officers?role=finance_officer')->assertOk();
        $this->assertCount(1, $list->json('data'));

        // Duplicate email (any case) is a validation error.
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/officers', [
                'name' => 'Copy', 'email' => 'NGOZI@example.com',
                'role' => 'admissions_officer',
            ])->assertUnprocessable();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function officer_provisioning_cannot_mint_admins_and_role_change_is_scoped(): void
    {
        Mail::fake();
        $admin = $this->tokenFor($this->makeUser('super_admin'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '0803');

        foreach (['super_admin', 'school_admin', 'parent', 'teacher'] as $role) {
            $this->withHeader('Authorization', 'Bearer ' . $admin)
                ->postJson('/api/v1/admin/officers', [
                    'name' => 'Escalation', 'email' => "esc-{$role}@example.com",
                    'role' => $role,
                ])->assertUnprocessable();
        }

        $officer = $this->makeUser('admissions_officer');
        $changed = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->patchJson('/api/v1/admin/officers/' . $officer->id, [
                'role' => 'finance_officer',
            ])->assertOk();
        $this->assertSame('finance_officer', $changed->json('data.role'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'officer.updated']);

        // Cannot promote an officer to admin, nor touch non-officers.
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->patchJson('/api/v1/admin/officers/' . $officer->id, ['role' => 'super_admin'])
            ->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->patchJson('/api/v1/admin/officers/' . $parent->user_id, ['role' => 'finance_officer'])
            ->assertNotFound();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/officers/' . $parent->user_id . '/resend-setup')
            ->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function officer_resend_setup_and_disable_enable_flow(): void
    {
        Mail::fake();
        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $officer = $this->makeUser('admissions_officer', verified: false);

        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/officers/' . $officer->id . '/resend-setup')
            ->assertOk();
        Mail::assertQueued(VerifyEmailMail::class);
        Mail::assertQueued(ResetPasswordMail::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'officer.setup_resent']);

        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/users/' . $officer->id . '/disable')->assertOk();
        // Disabled officers get no fresh setup links.
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/officers/' . $officer->id . '/resend-setup')
            ->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/users/' . $officer->id . '/enable')->assertOk();
        $this->assertSame('active', $officer->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function officers_cannot_provision_officers(): void
    {
        foreach (['admissions_officer', 'finance_officer', 'teacher', 'parent'] as $role) {
            $token = $this->tokenFor($this->makeUser($role));
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/officers')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/officers', [
                    'name' => 'X', 'email' => 'x-' . $role . '@example.com',
                    'role' => 'finance_officer',
                ])->assertForbidden();
        }
    }

    // -------------------------------------------------------------- calendar

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_calendar_includes_internal_events_and_terms_parent_feed_does_not(): void
    {
        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $parent = $this->makeParent('Adaeze Obi', 'adaeze@example.com', '0803');
        $creator = User::where('role', 'school_admin')->first();

        Event::create(['title' => 'Public Open Day', 'is_public' => true,
            'event_date' => now()->addDays(3), 'created_by' => $creator->id]);
        Event::create(['title' => 'Internal Staff Meeting', 'is_public' => false,
            'event_date' => now()->addDays(4), 'created_by' => $creator->id]);
        // Multi-day event that started before the window, runs into it.
        Event::create(['title' => 'Spanning Fair', 'is_public' => false,
            'event_date' => now()->subDays(2), 'end_date' => now()->addDays(2),
            'created_by' => $creator->id]);

        Term::create([
            'academic_session_id' => \App\Models\AcademicSession::first()->id,
            'name' => 'Window Term',
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(40)->toDateString(),
            'is_current' => false,
        ]);

        $from = now()->toDateString();
        $to = now()->addDays(30)->toDateString();
        $calendar = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->getJson("/api/v1/admin/calendar?from={$from}&to={$to}")->assertOk();
        $titles = collect($calendar->json('data.events'))->pluck('title');
        $this->assertContains('Public Open Day', $titles);
        $this->assertContains('Internal Staff Meeting', $titles);
        $this->assertContains('Spanning Fair', $titles);
        $this->assertNotEmpty($calendar->json('data.terms'));

        $parentFeed = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($parent->user))
            ->getJson("/api/v1/parent/calendar?from={$from}&to={$to}")->assertOk();
        $parentTitles = collect($parentFeed->json('data.events'))->pluck('title');
        $this->assertContains('Public Open Day', $parentTitles);
        $this->assertNotContains('Internal Staff Meeting', $parentTitles);

        $officer = $this->tokenFor($this->makeUser('finance_officer'));
        $this->withHeader('Authorization', 'Bearer ' . $officer)
            ->getJson('/api/v1/admin/calendar')->assertForbidden();
    }

    // ------------------------------------------- subjects / sessions guards

    #[\PHPUnit\Framework\Attributes\Test]
    public function subjects_and_sessions_crud_guards_hold_for_new_pages(): void
    {
        $admin = $this->tokenFor($this->makeUser('school_admin'));
        $officer = $this->tokenFor($this->makeUser('admissions_officer'));

        $subject = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/subjects', ['name' => 'Mathematics', 'code' => 'MTH'])
            ->assertCreated();
        $subjectId = $subject->json('data.id');
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->putJson('/api/v1/admin/subjects/' . $subjectId, ['name' => 'Further Mathematics'])
            ->assertOk()->assertJsonPath('data.name', 'Further Mathematics');
        $this->withHeader('Authorization', 'Bearer ' . $officer)
            ->getJson('/api/v1/admin/subjects')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->deleteJson('/api/v1/admin/subjects/' . $subjectId)->assertOk();

        // Current session/term cannot be deleted; set-current is exclusive.
        $currentSession = \App\Models\AcademicSession::where('is_current', true)->first();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->deleteJson('/api/v1/admin/academic-sessions/' . $currentSession->id)
            ->assertUnprocessable();
        $newSession = $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/academic-sessions', [
                'name' => '2026/2027', 'start_date' => '2026-09-01',
                'end_date' => '2027-07-31', 'is_current' => false,
            ])->assertCreated();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->putJson('/api/v1/admin/academic-sessions/' . $newSession->json('data.id'), [
                'name' => '2026/2027 (revised)',
            ])->assertOk()->assertJsonPath('data.name', '2026/2027 (revised)');
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->postJson('/api/v1/admin/academic-sessions/' . $newSession->json('data.id') . '/set-current')
            ->assertOk()->assertJsonPath('data.is_current', true);
        $this->assertFalse($currentSession->fresh()->is_current);
        // Now the old session is in use (terms/classes) — delete guarded.
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->deleteJson('/api/v1/admin/academic-sessions/' . $currentSession->id)
            ->assertUnprocessable();

        $currentTerm = Term::where('is_current', true)->first();
        $this->withHeader('Authorization', 'Bearer ' . $admin)
            ->deleteJson('/api/v1/admin/terms/' . $currentTerm->id)
            ->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer ' . $officer)
            ->getJson('/api/v1/admin/terms')->assertForbidden();
    }

    // --------------------------------------------------------------- helpers

    private function makeUser(string $role, bool $verified = true): User
    {
        $this->seq++;

        return User::create([
            'name' => ucfirst(str_replace('_', ' ', $role)) . ' ' . $this->seq,
            'email' => $role . '-' . $this->seq . '@example.com',
            'password' => Hash::make('password12345'),
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => $verified ? now() : null,
        ]);
    }

    private function makeParent(string $name, string $email, string $phone): ParentModel
    {
        $user = User::create([
            'name' => $name, 'email' => $email,
            'password' => Hash::make('password12345'),
            'role' => 'parent', 'status' => 'active',
            'email_verified_at' => now(),
        ]);

        return ParentModel::create([
            'user_id' => $user->id, 'phone' => $phone,
            'address' => '1 Test Street', 'occupation' => 'Engineer',
        ]);
    }

    private function makeStudent(
        ParentModel $parent,
        ?SchoolClass $class,
        string $first,
        string $last,
        string $status = 'active',
        string $gender = 'female'
    ): Student {
        $this->seq++;

        return Student::create([
            'admission_number' => 'ADM-' . $this->seq,
            'first_name' => $first, 'last_name' => $last,
            'date_of_birth' => '2015-01-01', 'gender' => $gender,
            'class_id' => $class?->id, 'parent_id' => $parent->id,
            'status' => $status,
        ]);
    }

    private function tokenFor(User $user): string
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

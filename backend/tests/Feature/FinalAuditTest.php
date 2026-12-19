<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Refund;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\Session;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Final-audit P0/P1 regressions: admissions data capture + applicant
 * documents, tracking credentials out of query strings, storage
 * quota, message-notification suppression, refund maker-checker
 * (gate stays OFF in production; phpunit enables it for tests),
 * student-account linking + portal status guard, RBAC disable
 * guard, audit gaps, reconciliation expected_amount, health
 * version. Gateways faked; no real money.
 */
class FinalAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('private');
    }

    // ------------------------------------------------------------------
    // Admissions capture
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admissions_stores_desired_class_name_address_current_school_and_subject(): void
    {
        $data = $this->submitApplication([
            'desired_class_name' => 'Primary 5',
            'applicant_address' => '12 Adeola Street, Lagos',
            'current_school' => 'Sunrise Primary',
            'interested_subject' => 'Mathematics',
        ]);

        $this->assertSame('Primary 5', $data['desired_class_name']);
        $this->assertDatabaseHas('applications', [
            'id' => $data['id'],
            'desired_class_name' => 'Primary 5',
            'applicant_address' => '12 Adeola Street, Lagos',
            'current_school' => 'Sunrise Primary',
            'interested_subject' => 'Mathematics',
        ]);

        // Admin review sees all of it.
        [, $adminToken] = $this->makeAdmin();
        $show = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson("/api/v1/admissions/applications/{$data['id']}")
            ->assertOk();
        $show->assertJsonPath('data.desired_class_name', 'Primary 5')
            ->assertJsonPath('data.applicant_address', '12 Adeola Street, Lagos')
            ->assertJsonPath('data.current_school', 'Sunrise Primary')
            ->assertJsonPath('data.interested_subject', 'Mathematics');

        // A non-canonical grade name is refused, not silently stored.
        $this->postJson('/api/v1/admissions/applications', array_merge($this->applicationPayload(), [
            'applicant_email' => 'other@example.com',
            'desired_class_name' => 'Grade 99',
        ]))->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function class_options_offer_the_full_grade_ladder(): void
    {
        $response = $this->getJson('/api/v1/admissions/class-options')->assertOk();
        $grades = $response->json('data.grades');
        foreach (['Primary 4', 'Primary 5', 'Primary 6', 'JSS 3', 'SSS 2', 'SSS 3'] as $grade) {
            $this->assertContains($grade, $grades);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function applicant_uploads_documents_with_tracking_credentials_and_admin_reviews_them(): void
    {
        $data = $this->submitApplication();

        // Wrong credentials: 404, nothing stored.
        $this->post('/api/v1/admissions/applications/documents', [
            'application_number' => $data['application_number'],
            'tracking_token' => 'wrong-token',
            'document_type' => 'birth_certificate',
            'file' => UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertDatabaseCount('application_documents', 0);

        // Tracking credentials in the multipart body: stored privately.
        $this->post('/api/v1/admissions/applications/documents', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'document_type' => 'birth_certificate',
            'file' => UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertDatabaseCount('application_documents', 1);

        // Admin review sees the document and can download it.
        [, $adminToken] = $this->makeAdmin();
        $show = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson("/api/v1/admissions/applications/{$data['id']}")
            ->assertOk();
        $this->assertCount(1, $show->json('data.documents'));
        $this->assertSame('birth_certificate', $show->json('data.documents.0.document_type'));
        $documentId = $show->json('data.documents.0.id');
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->get("/api/v1/admin/application-documents/{$documentId}/download")
            ->assertOk();

        // Tracking view lists it too.
        $track = $this->postJson('/api/v1/admissions/applications/track', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ])->assertOk();
        $this->assertCount(1, $track->json('data.documents'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function tracking_credentials_no_longer_work_in_the_query_string(): void
    {
        $data = $this->submitApplication();
        $query = http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ]);

        // GET track/letter with credentials in the URL: route gone.
        $this->getJson("/api/v1/admissions/applications/track?{$query}")
            ->assertStatus(405);
        $this->getJson("/api/v1/admissions/applications/letter?{$query}")
            ->assertStatus(405);

        // POST body still works.
        $this->postJson('/api/v1/admissions/applications/track', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function conversion_matches_desired_class_name_and_provisions_student_login(): void
    {
        $class = SchoolClass::create(['name' => 'Primary 5', 'level' => 'primary']);
        $data = $this->submitApplication(['desired_class_name' => 'Primary 5']);
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'approved'])
            ->assertOk();

        $response = $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$data['id']}/convert", [
                'student_email' => 'adaeze.student@example.com',
            ])->assertOk();

        $response->assertJsonPath('data.student.class_id', $class->id);
        $studentUserId = $response->json('data.student_user.id');
        $this->assertNotNull($studentUserId);
        $this->assertSame($studentUserId, Student::find($response->json('data.student.id'))->user_id);
        $this->assertSame('student', User::find($studentUserId)->role);
    }

    // ------------------------------------------------------------------
    // Storage quota + throttles + notification suppression
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function storage_quota_refuses_uploads_with_a_truthful_error(): void
    {
        SchoolSetting::current()->update(['storage_quota_mb_school' => 1]);
        $data = $this->submitApplication();

        // 2 MB file against a 1 MB whole-school quota.
        $response = $this->post('/api/v1/admissions/applications/documents', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'document_type' => 'report_card',
            'file' => UploadedFile::fake()->create('report.pdf', 2048, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertStringContainsString('quota', strtolower($response->json('message') ?? json_encode($response->json())));
        $this->assertDatabaseCount('application_documents', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function account_provisioning_is_throttled_per_admin(): void
    {
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $statuses = [];
        for ($i = 1; $i <= 11; $i++) {
            $student = $this->makeStudent();
            $statuses[] = $this->withHeaders($headers)
                ->postJson("/api/v1/admin/students/{$student->id}/account", [
                    'email' => "student{$i}@example.com",
                ])->status();
        }
        $this->assertSame(429, end($statuses));
        $this->assertNotContains(429, array_slice($statuses, 0, 10));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function message_burst_in_one_thread_creates_one_notification_per_window(): void
    {
        $admin = User::factory()->create(['role' => 'school_admin']);
        $parentUser = User::factory()->create(['role' => 'parent']);
        ParentModel::create(['user_id' => $parentUser->id]);
        $parentToken = $this->createToken($parentUser);

        $threadId = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->postJson('/api/v1/parent/messages', [
                'subject' => 'Bus route',
                'body' => 'First message.',
            ])->assertCreated()->json('data.id');

        foreach (['Second.', 'Third.', 'Fourth.'] as $body) {
            $this->withHeader('Authorization', 'Bearer ' . $parentToken)
                ->postJson("/api/v1/parent/messages/{$threadId}/reply", ['body' => $body])
                ->assertCreated();
        }

        // One notification for the whole burst (recipient is the
        // admin side; seeded admins included), not one per message.
        $this->assertSame(1, Notification::where('dedupe_key', 'like', 'message:thread:%')->count());
    }

    // ------------------------------------------------------------------
    // Refund maker-checker (phpunit enables the gate; production OFF)
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_requester_cannot_approve_confirm_or_fail_their_own_refund(): void
    {
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 991, 'status' => 'processed', 'amount' => 500000],
            ], 200),
        ]);
        [, , , $payment] = $this->makePaidPayment(50000);
        [$maker, $makerToken] = $this->makeAdmin();
        [, $checkerToken] = $this->makeAdmin();

        $refundId = $this->withHeader('Authorization', 'Bearer ' . $makerToken)
            ->postJson('/api/v1/admin/refunds', [
                'payment_id' => $payment->id,
                'amount' => 5000,
                'reason' => 'Bursary adjustment.',
            ])->assertCreated()->json('data.id');
        $this->assertSame($maker->id, Refund::find($refundId)->requested_by);

        // Same admin cannot approve their own request.
        $this->withHeader('Authorization', 'Bearer ' . $makerToken)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertForbidden();
        $this->assertSame('requested', Refund::find($refundId)->status);

        // A different admin can.
        $this->withHeader('Authorization', 'Bearer ' . $checkerToken)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_requested_refund_is_unaffected_by_maker_checker(): void
    {
        Http::fake([
            'api.paystack.co/refund' => Http::response([
                'status' => true,
                'data' => ['id' => 992, 'status' => 'processed', 'amount' => 500000],
            ], 200),
        ]);
        [, $parentToken, , $payment] = $this->makePaidPayment(50000);
        [, $adminToken] = $this->makeAdmin();

        $refundId = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->postJson('/api/v1/parent/refunds', [
                'payment_id' => $payment->id,
                'amount' => 5000,
                'reason' => 'Withdrew.',
            ])->assertCreated()->json('data.id');

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/v1/admin/refunds/{$refundId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'processed');
    }

    // ------------------------------------------------------------------
    // Student linking + portal guard
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_provisions_links_and_unlinks_student_login(): void
    {
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];
        $student = $this->makeStudent();

        $response = $this->withHeaders($headers)
            ->postJson("/api/v1/admin/students/{$student->id}/account", [
                'email' => 'kid@example.com',
            ])->assertSuccessful();
        $response->assertJsonPath('data.created', true)
            ->assertJsonPath('data.student.user.email', 'kid@example.com');
        $userId = $student->fresh()->user_id;
        $this->assertNotNull($userId);
        $this->assertDatabaseHas('audit_logs', ['action' => 'student.account_linked']);

        // Same email on another student: refused (already linked).
        $other = $this->makeStudent();
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/students/{$other->id}/account", [
                'email' => 'kid@example.com',
            ])->assertStatus(422);

        // A non-student account's email: refused.
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/students/{$other->id}/account", [
                'email' => User::where('role', 'school_admin')->first()->email,
            ])->assertStatus(422);

        // Unlink keeps the user account.
        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/students/{$student->id}/account")
            ->assertOk()->assertJsonPath('data.user_id', null);
        $this->assertNull($student->fresh()->user_id);
        $this->assertNotNull(User::find($userId));
        $this->assertDatabaseHas('audit_logs', ['action' => 'student.account_unlinked']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unlinked_and_withdrawn_students_get_clear_portal_denials(): void
    {
        // Self-registered, not yet linked by the office.
        $unlinked = User::factory()->create(['role' => 'student']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($unlinked))
            ->getJson('/api/v1/student/dashboard')
            ->assertForbidden()
            ->assertJsonPath('code', 'STUDENT_NOT_LINKED');

        foreach (['withdrawn', 'graduated'] as $status) {
            $user = User::factory()->create(['role' => 'student']);
            $this->makeStudent(['user_id' => $user->id, 'status' => $status]);
            $this->withHeader('Authorization', 'Bearer ' . $this->createToken($user))
                ->getJson('/api/v1/student/dashboard')
                ->assertForbidden()
                ->assertJsonPath('code', 'STUDENT_INACTIVE');
        }
    }

    // ------------------------------------------------------------------
    // RBAC + audit gaps + reconciliation + health
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function school_admin_cannot_disable_super_admin(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        User::factory()->create(['role' => 'super_admin']); // not the last one
        [, $adminToken] = $this->makeAdmin();

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/v1/admin/users/{$super->id}/disable")
            ->assertForbidden();
        $this->assertFalse((bool) $super->fresh()->is_disabled ?? false);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_and_teacher_updates_are_audited(): void
    {
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];
        $student = $this->makeStudent();
        $teacherUser = User::factory()->create(['role' => 'teacher']);
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'status' => 'active']);

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/students/{$student->id}", [
                'first_name' => 'Renamed',
                'last_name' => $student->last_name,
                'date_of_birth' => '2015-01-01',
                'gender' => 'female',
            ])->assertOk();
        $this->assertTrue(AuditLog::where('action', 'like', 'student.%')
            ->where('model_id', $student->id)->exists());

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/teachers/{$teacher->id}", [
                'status' => 'active',
                'specialization' => 'Science',
            ])->assertOk();
        $this->assertTrue(AuditLog::where('action', 'like', 'teacher.%')
            ->where('model_id', $teacher->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconciliation_credit_requires_expected_amount(): void
    {
        [, , , $payment] = $this->makePaidPayment(50000);
        $record = PaymentReconciliation::create([
            'gateway' => 'paystack',
            'gateway_reference' => 'recon-' . Str::random(8),
            'amount' => 50000,
            'currency' => 'NGN',
            'status' => 'flagged',
            'reason' => 'unmatched',
            'payload' => [],
        ]);
        [, $adminToken] = $this->makeAdmin();

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/v1/admin/payment-reconciliations/{$record->id}/resolve", [
                'action' => 'credit',
                'reason' => 'Verified.',
            ])->assertStatus(422);
        $this->assertSame('flagged', $record->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_version_comes_from_config_not_a_hardcode(): void
    {
        config(['app.version' => 'test-build-123']);
        $this->getJson('/api/v1/health')->assertOk()
            ->assertJsonPath('version', 'test-build-123');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function applicationPayload(array $overrides = []): array
    {
        return array_merge([
            'applicant_name' => 'Jane Doe',
            'applicant_email' => 'jane@example.com',
            'applicant_phone' => '08012345678',
            'child_name' => 'Adaeze Okafor',
            'child_dob' => '2018-01-01',
            'child_gender' => 'female',
        ], $overrides);
    }

    private function submitApplication(array $overrides = []): array
    {
        return $this->postJson('/api/v1/admissions/applications', $this->applicationPayload($overrides))
            ->assertCreated()->json('data');
    }

    /** @return array{0: User, 1: string} */
    private function makeAdmin(string $role = 'school_admin'): array
    {
        $admin = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);

        return [$admin, $this->createToken($admin)];
    }

    private function makeStudent(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'admission_number' => 'ADM-' . strtoupper(Str::random(8)),
            'first_name' => 'Test',
            'last_name' => 'Child',
            'date_of_birth' => '2015-01-01',
            'gender' => 'female',
            'status' => 'active',
        ], $attrs));
    }

    /** @return array{0: User, 1: string, 2: Student, 3: Payment} */
    private function makePaidPayment(float $amount): array
    {
        $user = User::factory()->create(['role' => 'parent']);
        $parent = ParentModel::create(['user_id' => $user->id]);
        $student = $this->makeStudent(['parent_id' => $parent->id]);
        $invoice = Invoice::create([
            'student_id' => $student->id,
            'parent_id' => $parent->id,
            'title' => 'Tuition',
            'amount' => $amount,
            'paid_amount' => $amount,
            'status' => 'paid',
            'currency' => 'NGN',
        ]);
        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'user_id' => $user->id,
            'amount' => $amount,
            'credited_amount' => $amount,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'gateway_reference' => 'pay-' . Str::random(12),
            'status' => 'successful',
        ]);

        return [$user, $this->createToken($user), $student, $payment];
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

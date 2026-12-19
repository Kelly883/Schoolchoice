<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Mail\ApplicantMessageMail;
use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\AdmissionSlot;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Admissions completion (PRD Phase 7): application fee via the
 * existing payments engine, exam/interview scheduling, admission
 * letter, enrollment conversion, applicant communication,
 * search/filter/CSV export. Gateways are Http::fake'd; mail is faked.
 */
class AdmissionsCompletionTest extends TestCase
{
    // ------------------------------------------------------------------
    // Application fee configuration + snapshot
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function fee_disabled_by_default_means_no_invoice_and_no_gate(): void
    {
        [$data] = $this->submitApplication();

        $this->assertSame('not_required', $data['fee']['status']);
        $this->assertFalse($data['fee']['required']);
        $this->assertDatabaseCount('invoices', 0);

        // Paying is a clean 422, and review can proceed without a fee.
        $this->postJson('/api/v1/admissions/applications/fee/pay', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'gateway' => 'paystack',
        ])->assertStatus(422);

        [, $adminToken] = $this->makeAdmin();
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'under_review'])
            ->assertOk()
            ->assertJsonPath('data.status', 'under_review');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function tracking_token_is_hashed_and_authenticates_tracking(): void
    {
        [$data] = $this->submitApplication(email: 'mum@example.com');

        $application = Application::find($data['id']);
        $this->assertNotEmpty($data['tracking_token']);
        $this->assertSame(hash('sha256', $data['tracking_token']), $application->tracking_token_hash);
        $this->assertStringNotContainsString($data['tracking_token'], json_encode($application->toArray()));

        // Token alone works; email alone (legacy pair) works.
        $this->getJson('/api/v1/admissions/applications/track?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ]))->assertOk()->assertJsonPath('data.application_number', $data['application_number']);

        $this->getJson('/api/v1/admissions/applications/track?' . http_build_query([
            'application_number' => $data['application_number'],
            'applicant_email' => 'MUM@example.com',
        ]))->assertOk();

        // Wrong token, and right token with wrong email, are both 404.
        $this->getJson('/api/v1/admissions/applications/track?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => 'wrong-token',
        ]))->assertNotFound();
        $this->getJson('/api/v1/admissions/applications/track?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'applicant_email' => 'other@example.com',
        ]))->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function fee_amount_is_snapshotted_at_submission_and_admin_configurable(): void
    {
        [, $adminToken] = $this->makeAdmin();

        // Admin configures the fee through settings.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->putJson('/api/v1/admin/settings/school', [
                'school_name' => 'Test School',
                'application_fee_enabled' => true,
                'application_fee_amount' => 15000,
            ])->assertOk()
            ->assertJsonPath('data.application_fee_required', true)
            ->assertJsonPath('data.application_fee_amount', '15000.00');

        [$data] = $this->submitApplication();
        $this->assertSame('unpaid', $data['fee']['status']);
        $this->assertSame('15000.00', $data['fee']['amount']);
        $this->assertDatabaseHas('invoices', [
            'application_id' => $data['id'],
            'kind' => 'application_fee',
            'student_id' => null,
            'amount' => '15000.00',
            'status' => 'pending',
        ]);

        // Changing the configured fee does not reprice this application.
        SchoolSetting::current()->update(['application_fee_amount' => 20000]);
        $this->assertSame('15000.00', (string) Invoice::first()->amount);

        // Zero amount disables the requirement even when enabled.
        SchoolSetting::current()->update(['application_fee_amount' => 0]);
        [$second] = $this->submitApplication(email: 'second@example.com');
        $this->assertSame('not_required', $second['fee']['status']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function settings_fee_and_branding_validation(): void
    {
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            'school_name' => 'Test School',
            'application_fee_amount' => -5,
        ])->assertUnprocessable();

        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            'school_name' => 'Test School',
            'brand_primary_color' => 'red;}</style><script>',
        ])->assertUnprocessable();

        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            'school_name' => 'Test School',
            'logo_url' => 'javascript:alert(1)',
        ])->assertUnprocessable();
    }

    // ------------------------------------------------------------------
    // Fee payment through the existing engine
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function fee_payment_is_server_derived_and_reconciles_exactly_once(): void
    {
        $this->enableFee(15000);
        [$data] = $this->submitApplication();
        $this->fakePaystackInitialize();

        // Client-supplied amount must be ignored: full fee is charged.
        $response = $this->postJson('/api/v1/admissions/applications/fee/pay', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'gateway' => 'paystack',
            'amount' => 1,
        ]);
        $response->assertOk()
            ->assertJsonPath('data.payment.amount', '15000.00')
            ->assertJsonPath('data.payment.user_id', null)
            ->assertJsonPath('data.authorization_url', 'https://checkout.paystack.com/test123');
        $reference = $response->json('data.reference');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
            && $request['amount'] === 1500000
            && $request['email'] === 'parent@example.com'
            && ($request['metadata']['application_id'] ?? null) === $data['id']);

        $this->fakePaystackVerify(1500000);
        $this->postJson('/api/v1/admissions/applications/fee/verify', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'gateway' => 'paystack',
            'reference' => $reference,
        ])->assertOk()
            ->assertJsonPath('data.payment.status', 'successful')
            ->assertJsonPath('data.fee.status', 'paid')
            ->assertJsonPath('data.fee.balance', '0.00');

        // Duplicate webhook + duplicate verify credit nothing twice.
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => $reference, 'amount' => 1500000, 'currency' => 'NGN', 'status' => 'success'],
        ])->assertOk();
        $invoice = Invoice::where('application_id', $data['id'])->first();
        $this->assertSame('15000.00', (string) $invoice->paid_amount);
        $this->assertSame('paid', $invoice->status);
        $this->assertDatabaseCount('receipts', 1);

        // Tracking shows paid; paying again is refused.
        $this->getJson('/api/v1/admissions/applications/track?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ]))->assertOk()->assertJsonPath('data.fee.status', 'paid');

        $this->postJson('/api/v1/admissions/applications/fee/pay', [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'gateway' => 'paystack',
        ])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function fee_webhook_reconciles_without_verify_and_wrong_credentials_cannot_pay(): void
    {
        $this->enableFee(10000);
        [$data] = $this->submitApplication();
        [$other] = $this->submitApplication(email: 'other@example.com');
        $this->fakePaystackInitialize();

        // Wrong token / wrong email cannot start a checkout.
        $this->postJson('/api/v1/admissions/applications/fee/pay', [
            'application_number' => $data['application_number'],
            'tracking_token' => 'nope',
            'gateway' => 'paystack',
        ])->assertNotFound();
        $this->assertDatabaseCount('payments', 0);

        $reference = $this->postJson('/api/v1/admissions/applications/fee/pay', [
            'application_number' => $data['application_number'],
            'applicant_email' => 'parent@example.com',
            'gateway' => 'paystack',
        ])->assertOk()->json('data.reference');

        // Another applicant cannot verify this reference.
        $this->postJson('/api/v1/admissions/applications/fee/verify', [
            'application_number' => $other['application_number'],
            'tracking_token' => $other['tracking_token'],
            'gateway' => 'paystack',
            'reference' => $reference,
        ])->assertNotFound();

        // Signed webhook alone settles it (exactly-once path).
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => $reference, 'amount' => 1000000, 'currency' => 'NGN', 'status' => 'success'],
        ])->assertOk();
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => $reference, 'amount' => 1000000, 'currency' => 'NGN', 'status' => 'success'],
        ])->assertOk();

        $invoice = Invoice::where('application_id', $data['id'])->first();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('10000.00', (string) $invoice->paid_amount);
        $this->assertDatabaseCount('receipts', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function generic_checkout_refuses_application_fee_invoices(): void
    {
        $this->enableFee(10000);
        [$data] = $this->submitApplication();
        [, $adminToken] = $this->makeAdmin();
        $invoice = Invoice::where('application_id', $data['id'])->first();

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/payments/paystack/initialize', ['invoice_id' => $invoice->id])
            ->assertStatus(422);
        $this->assertDatabaseCount('payments', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unpaid_fee_gates_review_and_scheduling(): void
    {
        $this->enableFee(10000);
        [$data] = $this->submitApplication();
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'approved'])
            ->assertStatus(422);

        $slot = $this->makeSlot($adminToken);
        $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$data['id']}/schedule", ['slot_id' => $slot['id']])
            ->assertStatus(422);

        // Rejection/waitlist remain available; once paid, review opens.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'waitlisted'])
            ->assertOk();
        Invoice::where('application_id', $data['id'])
            ->update(['paid_amount' => 10000, 'status' => 'paid', 'paid_at' => now()]);
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'under_review'])
            ->assertOk();
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function stale_fee_checkout_settling_late_creates_system_refund_without_requester(): void
    {
        $this->enableFee(10000);
        [$data] = $this->submitApplication();
        $this->fakePaystackInitialize();
        $creds = [
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
            'gateway' => 'paystack',
        ];

        $firstReference = $this->postJson('/api/v1/admissions/applications/fee/pay', $creds)
            ->assertOk()->json('data.reference');

        // First checkout goes stale (reservation expires), applicant
        // starts a second checkout and pays that one.
        Payment::where('gateway_reference', $firstReference)->update([
            'created_at' => now()->subHours(25),
            'reservation_refreshed_at' => now()->subHours(25),
        ]);
        $secondReference = $this->postJson('/api/v1/admissions/applications/fee/pay', $creds)
            ->assertOk()->json('data.reference');
        $this->assertNotSame($firstReference, $secondReference);

        $this->fakePaystackVerify(1000000);
        $this->postJson('/api/v1/admissions/applications/fee/verify', [
            ...$creds,
            'reference' => $secondReference,
        ])->assertOk()->assertJsonPath('data.fee.status', 'paid');

        // The stale checkout then settles at the gateway too: the
        // invoice must not be credited twice, and the excess becomes
        // an automatic refund request with no requesting user (the
        // applicant has no account), for admin approval.
        $this->postPaystackWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => $firstReference, 'amount' => 1000000, 'currency' => 'NGN', 'status' => 'success'],
        ])->assertOk();

        $invoice = Invoice::where('application_id', $data['id'])->first();
        $this->assertSame('10000.00', (string) $invoice->paid_amount);
        $this->assertDatabaseHas('refunds', [
            'invoice_id' => $invoice->id,
            'requested_by' => null,
            'amount' => '10000.00',
            'status' => 'requested',
        ]);
    }

    // ------------------------------------------------------------------
    // Scheduling
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function scheduling_capacity_transitions_and_tracking_visibility(): void
    {
        Mail::fake();
        [$first] = $this->submitApplication(email: 'first@example.com');
        [$second] = $this->submitApplication(email: 'second@example.com');
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $slot = $this->makeSlot($adminToken, capacity: 1);
        $this->assertSame(1, $slot['seats_available']);

        $assigned = $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$first['id']}/schedule", ['slot_id' => $slot['id']])
            ->assertCreated()
            ->assertJsonPath('data.application.status', 'exam_scheduled')
            ->assertJsonPath('data.assignment.type', 'exam')
            ->json('data.assignment');

        // Capacity guard: second applicant cannot take the same seat.
        $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$second['id']}/schedule", ['slot_id' => $slot['id']])
            ->assertStatus(422);
        $this->assertSame('pending', Application::find($second['id'])->status);

        // Applicant sees the schedule via tracking; mail was queued.
        $this->getJson('/api/v1/admissions/applications/track?' . http_build_query([
            'application_number' => $first['application_number'],
            'tracking_token' => $first['tracking_token'],
        ]))->assertOk()
            ->assertJsonPath('data.schedule.0.type', 'exam')
            ->assertJsonPath('data.schedule.0.venue', 'Main Hall');
        Mail::assertQueued(ApplicantMessageMail::class);
        $this->assertDatabaseHas('application_communications', [
            'application_id' => $first['id'],
            'template' => 'schedule',
            'status' => 'queued',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admissions.applicant_scheduled',
            'model_id' => $first['id'],
        ]);

        // Capacity cannot shrink below seats taken.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/slots/{$slot['id']}", ['capacity' => 1])
            ->assertOk();
        // Outcome recording, then re-assign revives the same row.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/schedule-assignments/{$assigned['id']}", ['status' => 'completed'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$first['id']}/schedule", ['slot_id' => $slot['id'], 'notify' => false])
            ->assertCreated();
        $this->assertDatabaseCount('application_schedule_assignments', 1);

        // Cancelling the assignment reverts the application status.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/schedule-assignments/{$assigned['id']}", ['status' => 'cancelled'])
            ->assertOk();
        $this->assertSame('under_review', Application::find($first['id'])->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reschedule_cancels_previous_slot_of_same_type_and_slot_cancel_releases(): void
    {
        Mail::fake();
        [$data] = $this->submitApplication();
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $examA = $this->makeSlot($adminToken, type: 'exam');
        $examB = $this->makeSlot($adminToken, type: 'exam', venue: 'Annex');
        $interview = $this->makeSlot($adminToken, type: 'interview');

        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/schedule", ['slot_id' => $examA['id'], 'notify' => false])->assertCreated();
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/schedule", ['slot_id' => $examB['id'], 'notify' => false])->assertCreated();
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/schedule", ['slot_id' => $interview['id'], 'notify' => false])
            ->assertCreated()->assertJsonPath('data.application.status', 'interview_scheduled');

        // Exam A cancelled by reschedule; exam B + interview active.
        $active = Application::find($data['id'])->scheduleAssignments()->where('status', 'assigned')->pluck('slot_id')->all();
        $this->assertEqualsCanonicalizing([$examB['id'], $interview['id']], $active);

        // Cancelling a slot releases its assigned applicants.
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/slots/{$interview['id']}", ['status' => 'cancelled'])
            ->assertOk();
        $this->assertDatabaseHas('application_schedule_assignments', [
            'slot_id' => $interview['id'],
            'status' => 'cancelled',
        ]);
        // And a cancelled slot accepts no new assignments.
        $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$data['id']}/schedule", ['slot_id' => $interview['id'], 'notify' => false])
            ->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function scheduling_requires_admin_role(): void
    {
        $parent = User::factory()->create(['role' => 'parent']);
        $token = $this->createToken($parent);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admissions/slots', [
                'type' => 'exam',
                'starts_at' => now()->addDays(3)->toIso8601String(),
                'venue' => 'Hall',
                'capacity' => 10,
            ])->assertForbidden();
        $this->assertDatabaseCount('admission_slots', 0);
    }

    // ------------------------------------------------------------------
    // Admission letter
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function letter_only_for_accepted_branded_and_audited(): void
    {
        SchoolSetting::current()->update([
            'school_name' => 'Bright <script>alert(1)</script> School',
            'logo_url' => 'https://example.com/logo.png',
            'brand_primary_color' => '#123abc',
            'brand_secondary_color' => '#0f172a',
            'contact_email' => 'office@example.com',
        ]);
        [$data] = $this->submitApplication(childName: 'Adaeze Okafor');
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        // Not accepted yet: both routes refuse.
        $this->withHeaders($headers)->get("/api/v1/admissions/applications/{$data['id']}/letter")
            ->assertForbidden();
        $this->get('/api/v1/admissions/applications/letter?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ]))->assertForbidden();

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'approved'])
            ->assertOk();

        $response = $this->get('/api/v1/admissions/applications/letter?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => $data['tracking_token'],
        ]));
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $html = $response->getContent();
        $this->assertStringContainsString('Adaeze Okafor', $html);
        $this->assertStringContainsString($data['application_number'], $html);
        $this->assertStringContainsString('#123abc', $html);
        $this->assertStringContainsString('https://example.com/logo.png', $html);
        // School name is escaped, never raw markup.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        // Wrong tracking token cannot fetch it; admin can; both audited.
        $this->get('/api/v1/admissions/applications/letter?' . http_build_query([
            'application_number' => $data['application_number'],
            'tracking_token' => 'wrong',
        ]))->assertNotFound();
        $this->withHeaders($headers)->get("/api/v1/admissions/applications/{$data['id']}/letter")->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'admissions.letter_downloaded')
            ->where('model_id', $data['id'])->count());
    }

    // ------------------------------------------------------------------
    // Enrollment conversion
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function conversion_creates_student_and_parent_idempotently_with_setup_emails(): void
    {
        Mail::fake();
        $this->enableFee(10000);
        $class = SchoolClass::first();
        [$data] = $this->submitApplication(childName: 'Adaeze Okafor', desiredClassId: $class->id);
        Invoice::where('application_id', $data['id'])
            ->update(['paid_amount' => 10000, 'status' => 'paid', 'paid_at' => now()]);
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        // Not approved yet.
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/convert")
            ->assertStatus(422);
        $this->assertDatabaseCount('students', 0);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'approved'])
            ->assertOk();

        $response = $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$data['id']}/convert")
            ->assertOk()
            ->assertJsonPath('data.already_enrolled', false)
            ->assertJsonPath('data.setup_email_sent', true)
            ->assertJsonPath('data.application.status', 'enrolled')
            ->assertJsonPath('data.student.first_name', 'Adaeze')
            ->assertJsonPath('data.student.last_name', 'Okafor')
            ->assertJsonPath('data.student.class_id', $class->id)
            ->assertJsonPath('data.parent_user.email', 'parent@example.com')
            ->assertJsonPath('data.parent_user.email_verified', false);
        $studentId = $response->json('data.student.id');
        $this->assertStringStartsWith('ADM-', $response->json('data.student.admission_number'));

        // Fee invoice is now linked to the student.
        $this->assertSame($studentId, Invoice::where('application_id', $data['id'])->value('student_id'));

        // Setup emails: verification + password-set, no plaintext password.
        Mail::assertQueued(VerifyEmailMail::class);
        Mail::assertQueued(ResetPasswordMail::class);
        $user = User::where('email', 'parent@example.com')->first();
        $this->assertSame('parent', $user->role);
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseHas('parents', ['user_id' => $user->id, 'phone' => '08012345678']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admissions.enrollment_converted',
            'model_id' => $data['id'],
        ]);

        // Idempotent re-run: same records, no duplicates, no new mail.
        $this->withHeaders($headers)
            ->postJson("/api/v1/admissions/applications/{$data['id']}/convert")
            ->assertOk()
            ->assertJsonPath('data.already_enrolled', true)
            ->assertJsonPath('data.setup_email_sent', false)
            ->assertJsonPath('data.student.id', $studentId);
        $this->assertDatabaseCount('students', 1);
        $this->assertSame(1, User::where('email', 'parent@example.com')->count());
        $this->assertSame(1, Student::where('application_id', $data['id'])->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function converted_parent_can_verify_set_password_and_login(): void
    {
        Mail::fake();
        [$data] = $this->submitApplication();
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'approved'])
            ->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/convert")->assertOk();

        $verifyUrl = null;
        $resetUrl = null;
        Mail::assertQueued(VerifyEmailMail::class, function ($mail) use (&$verifyUrl) {
            $verifyUrl = $mail->verificationUrl;

            return true;
        });
        Mail::assertQueued(ResetPasswordMail::class, function ($mail) use (&$resetUrl) {
            $resetUrl = $mail->resetUrl;

            return true;
        });
        parse_str(parse_url($verifyUrl, PHP_URL_QUERY), $verifyParams);
        parse_str(parse_url($resetUrl, PHP_URL_QUERY), $resetParams);

        $this->postJson('/api/v1/auth/email/verify', [
            'email' => $verifyParams['email'],
            'token' => $verifyParams['token'],
        ])->assertOk();
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $resetParams['email'],
            'token' => $resetParams['token'],
            'password' => 'a-strong-password-1',
            'password_confirmation' => 'a-strong-password-1',
        ])->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'email' => 'parent@example.com',
            'password' => 'a-strong-password-1',
        ])->assertOk()->assertJsonPath('success', true);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function conversion_reuses_existing_parent_and_refuses_staff_email(): void
    {
        Mail::fake();
        $existingParent = User::factory()->create([
            'email' => 'parent@example.com',
            'role' => 'parent',
            'email_verified_at' => now(),
        ]);
        [$data] = $this->submitApplication();
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$data['id']}/status", ['status' => 'approved'])->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/convert")
            ->assertOk()
            ->assertJsonPath('data.parent_user.id', $existingParent->id)
            ->assertJsonPath('data.setup_email_sent', false);
        // No account-setup mail for a verified existing parent. (The
        // approved status change queues its admissions notification
        // mail — chunk 4 delivery — which is not a setup email.)
        Mail::assertNotQueued(ResetPasswordMail::class);
        Mail::assertNotQueued(VerifyEmailMail::class);

        // Staff email: refuse rather than hijack the account.
        User::factory()->create(['email' => 'teacher@example.com', 'role' => 'teacher']);
        [$second] = $this->submitApplication(email: 'teacher@example.com');
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$second['id']}/status", ['status' => 'approved'])->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$second['id']}/convert")
            ->assertStatus(422);
        $this->assertSame(0, Student::where('application_id', $second['id'])->count());
        $this->assertSame('approved', Application::find($second['id'])->status);
    }

    // ------------------------------------------------------------------
    // Communication + search/filter/export
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_message_queues_mail_and_records_log_templates_work(): void
    {
        Mail::fake();
        [$data] = $this->submitApplication();
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/message", [
            'subject' => 'Documents needed',
            'body' => 'Please bring the birth certificate.',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.recipient_email', 'parent@example.com');
        Mail::assertQueued(ApplicantMessageMail::class, fn ($mail) => $mail->subjectLine === 'Documents needed');

        // Template message fills subject/body from the application.
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/message", [
            'template' => 'status_change',
        ])->assertCreated()->assertJsonPath('data.template', 'status_change');

        // Custom message without subject/body is rejected.
        $this->withHeaders($headers)->postJson("/api/v1/admissions/applications/{$data['id']}/message", [])
            ->assertStatus(422);

        $this->withHeaders($headers)->getJson("/api/v1/admissions/applications/{$data['id']}/communications")
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admissions.applicant_messaged',
            'model_id' => $data['id'],
        ]);

        // Status change with notify emails the applicant too.
        $this->withHeaders($headers)->patchJson("/api/v1/admissions/applications/{$data['id']}/status", [
            'status' => 'under_review',
            'notify' => true,
        ])->assertOk();
        $this->assertDatabaseHas('application_communications', [
            'application_id' => $data['id'],
            'template' => 'status_change',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function queue_search_filters_and_csv_export_are_formula_safe(): void
    {
        $this->enableFee(10000);
        $class = SchoolClass::first();
        [$paid] = $this->submitApplication(email: 'alpha@example.com', childName: '=HYPERLINK("http://evil")', desiredClassId: $class->id);
        [$unpaid] = $this->submitApplication(email: 'beta@example.com', childName: 'Unpaid Child', phone: '08099998888');
        Invoice::where('application_id', $paid['id'])
            ->update(['paid_amount' => 10000, 'status' => 'paid', 'paid_at' => now()]);
        [, $adminToken] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        // Search by phone and by email.
        $this->withHeaders($headers)->getJson('/api/v1/admissions/applications?search=08099998888')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $unpaid['id']);
        $this->withHeaders($headers)->getJson('/api/v1/admissions/applications?search=ALPHA@example.com')
            ->assertOk()->assertJsonPath('data.total', 1);

        // Fee + class filters; queue rows carry fee state.
        $this->withHeaders($headers)->getJson('/api/v1/admissions/applications?fee=paid')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.fee.status', 'paid');
        $this->withHeaders($headers)->getJson('/api/v1/admissions/applications?fee=unpaid')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.fee.status', 'unpaid');
        $this->withHeaders($headers)->getJson("/api/v1/admissions/applications?class_id={$class->id}")
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->withHeaders($headers)->getJson('/api/v1/admissions/applications?schedule=unscheduled')
            ->assertOk()->assertJsonPath('data.total', 2);

        // CSV export: admin-only, formula cells escaped.
        $parent = User::factory()->create(['role' => 'parent']);
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($parent))
            ->get('/api/v1/admissions/applications/export')->assertForbidden();

        $response = $this->withHeaders($headers)->get('/api/v1/admissions/applications/export');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Application number', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);
        $this->assertStringContainsString('beta@example.com', $csv);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function enableFee(float $amount): void
    {
        SchoolSetting::current()->update([
            'application_fee_enabled' => true,
            'application_fee_amount' => $amount,
        ]);
    }

    /** @return array{0: array} submit response data */
    private function submitApplication(
        string $email = 'parent@example.com',
        string $childName = 'Jane Doe',
        string $phone = '08012345678',
        ?int $desiredClassId = null,
    ): array {
        $response = $this->postJson('/api/v1/admissions/applications', array_filter([
            'applicant_name' => 'John Doe',
            'applicant_email' => $email,
            'applicant_phone' => $phone,
            'child_name' => $childName,
            'child_dob' => '2018-01-01',
            'child_gender' => 'female',
            'desired_class_id' => $desiredClassId,
        ], fn ($v) => $v !== null));
        $response->assertCreated();

        return [$response->json('data')];
    }

    /** @return array{0: User, 1: string} */
    private function makeAdmin(): array
    {
        $admin = User::factory()->create([
            'role' => 'school_admin',
            'email_verified_at' => now(),
        ]);

        return [$admin, $this->createToken($admin)];
    }

    private function makeSlot(string $adminToken, string $type = 'exam', int $capacity = 20, string $venue = 'Main Hall'): array
    {
        return $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admissions/slots', [
                'type' => $type,
                'title' => ucfirst($type) . ' session',
                'starts_at' => now()->addDays(7)->setTime(9, 0)->toIso8601String(),
                'ends_at' => now()->addDays(7)->setTime(11, 0)->toIso8601String(),
                'venue' => $venue,
                'capacity' => $capacity,
            ])->assertCreated()->json('data');
    }

    private function fakePaystackInitialize(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test123',
                    'access_code' => 'test123',
                ],
            ], 200),
        ]);
    }

    private function fakePaystackVerify(int $amountKobo): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/*' => function ($request) use ($amountKobo) {
                $reference = basename(parse_url($request->url(), PHP_URL_PATH));

                return Http::response([
                    'status' => true,
                    'data' => [
                        'reference' => $reference,
                        'amount' => $amountKobo,
                        'currency' => 'NGN',
                        'status' => 'success',
                    ],
                ], 200);
            },
        ]);
    }

    private function postPaystackWebhook(array $payload)
    {
        $raw = json_encode($payload);
        $signature = hash_hmac('sha512', $raw, (string) config('services.paystack.secret_key'));

        return $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
        ], $raw);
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

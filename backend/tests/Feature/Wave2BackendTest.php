<?php

namespace Tests\Feature;

use App\Mail\NotificationMail;
use App\Models\AcademicSession;
use App\Models\Application;
use App\Models\Attendance;
use App\Models\ContactMessage;
use App\Models\Event;
use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\News;
use App\Models\Notification;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\SchoolSetting;
use App\Models\SchoolTour;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Backend wave 2: tours queue, confirmation/acknowledgement emails,
 * report cards, admission-letter decision date + placeholders,
 * dashboard metrics, bulk invoices / promotion / CSV import, capped
 * list search+pagination, notification gaps, validation, health /
 * public calendar / caching. Local only; refunds untouched (OFF).
 */
class Wave2BackendTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function makeUser(string $role, array $overrides = []): User
    {
        return User::create([
            'name' => ucfirst(str_replace('_', ' ', $role)) . ' ' . Str::random(4),
            'email' => $role . '-' . Str::random(8) . '@example.com',
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
            ...$overrides,
        ]);
    }

    private function headers(User $user): array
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

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function makeStudent(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'admission_number' => 'ADM-' . strtoupper(Str::random(8)),
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'date_of_birth' => '2016-05-01',
            'gender' => 'female',
            'status' => 'active',
        ], $attrs));
    }

    private function makeParentWithChild(array $childAttrs = []): array
    {
        $parentUser = $this->makeUser('parent');
        $parent = ParentModel::create(['user_id' => $parentUser->id]);
        $child = $this->makeStudent(['parent_id' => $parent->id, ...$childAttrs]);

        return [$parentUser, $parent, $child];
    }

    private function applicationPayload(array $overrides = []): array
    {
        return array_merge([
            'applicant_name' => 'Jane Doe',
            'applicant_email' => 'jane-' . strtolower(Str::random(6)) . '@example.com',
            'applicant_phone' => '08012345678',
            'child_name' => 'Adaeze Okafor',
            'child_dob' => now()->subYears(8)->toDateString(),
            'child_gender' => 'female',
        ], $overrides);
    }

    // ------------------------------------------------------------------
    // 1. Tours
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function tour_booking_emails_booker_notifies_staff_and_admin_can_list_search_filter(): void
    {
        $admin = $this->makeUser('school_admin');
        $officer = $this->makeUser('admissions_officer');
        $date = now()->addDays(5)->toDateString();

        $created = $this->postJson('/api/v1/admissions/tours', [
            'parent_name' => 'Tour Parent',
            'email' => 'tourparent@example.com',
            'phone' => '08012345678',
            'preferred_date' => $date,
            'preferred_time' => '10:30',
        ])->assertCreated()->json('data');

        Mail::assertQueued(NotificationMail::class, fn ($mail) => $mail->hasTo('tourparent@example.com'));
        $this->assertSame(1, Notification::where('user_id', $admin->id)
            ->where('type', 'tour_booked')->count());
        $this->assertSame(1, Notification::where('user_id', $officer->id)
            ->where('type', 'tour_booked')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'tour.booked', 'model_id' => $created['id']]);

        foreach (['/api/v1/admissions/tours', '/api/v1/admin/admissions/tours'] as $url) {
            $list = $this->withHeaders($this->headers($officer))
                ->getJson($url . '?search=tourparent&status=pending&date=' . $date)
                ->assertOk();
            $list->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.id', $created['id']);
            $this->withHeaders($this->headers($officer))
                ->getJson($url . '/' . $created['id'])->assertOk()
                ->assertJsonPath('data.email', 'tourparent@example.com');
        }

        // Parents cannot see the queue.
        $this->withHeaders($this->headers($this->makeUser('parent')))
            ->getJson('/api/v1/admin/admissions/tours')->assertForbidden();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function tour_validation_past_date_bad_time_and_capacity_with_override(): void
    {
        $this->postJson('/api/v1/admissions/tours', [
            'parent_name' => 'Past', 'email' => 'past@example.com', 'phone' => '0801',
            'preferred_date' => now()->subDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('preferred_date');

        $this->postJson('/api/v1/admissions/tours', [
            'parent_name' => 'Bad Time', 'email' => 'badtime@example.com', 'phone' => '0801',
            'preferred_date' => now()->addDays(3)->toDateString(), 'preferred_time' => '10am',
        ])->assertUnprocessable()->assertJsonValidationErrors('preferred_time');

        SchoolSetting::current()->update(['tour_capacity_per_slot' => 1]);
        $date = now()->addDays(4)->toDateString();
        $first = $this->postJson('/api/v1/admissions/tours', [
            'parent_name' => 'First', 'email' => 'first@example.com', 'phone' => '0801',
            'preferred_date' => $date, 'preferred_time' => '09:00',
        ])->assertCreated()->json('data');

        // Same slot now full for a different booker.
        $this->postJson('/api/v1/admissions/tours', [
            'parent_name' => 'Second', 'email' => 'second@example.com', 'phone' => '0801',
            'preferred_date' => $date, 'preferred_time' => '09:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('preferred_time');

        // A different time is fine; staff can force-reschedule into
        // the full slot only with override_capacity.
        $second = $this->postJson('/api/v1/admissions/tours', [
            'parent_name' => 'Second', 'email' => 'second@example.com', 'phone' => '0801',
            'preferred_date' => $date, 'preferred_time' => '11:00',
        ])->assertCreated()->json('data');

        $admin = $this->headers($this->makeUser('school_admin'));
        $this->withHeaders($admin)->patchJson('/api/v1/admin/admissions/tours/' . $second['id'], [
            'preferred_time' => '09:00',
        ])->assertUnprocessable();
        $this->withHeaders($admin)->patchJson('/api/v1/admin/admissions/tours/' . $second['id'], [
            'preferred_time' => '09:00', 'override_capacity' => true,
        ])->assertOk()->assertJsonPath('data.preferred_time', '09:00');
        $this->assertNotNull($first);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function tour_confirm_cancel_reschedule_emails_booker(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $tour = SchoolTour::create([
            'parent_name' => 'Booker', 'email' => 'booker@example.com', 'phone' => '0801',
            'preferred_date' => now()->addDays(6)->toDateString(),
            'preferred_time' => '10:00', 'status' => 'pending',
        ]);

        $this->withHeaders($admin)->patchJson('/api/v1/admissions/tours/' . $tour->id, [
            'status' => 'confirmed',
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');
        Mail::assertQueued(NotificationMail::class,
            fn ($mail) => $mail->hasTo('booker@example.com')
                && str_contains($mail->subjectLine, 'confirmed'));

        $newDate = now()->addDays(9)->toDateString();
        $this->withHeaders($admin)->patchJson('/api/v1/admissions/tours/' . $tour->id, [
            'preferred_date' => $newDate, 'preferred_time' => '12:00',
        ])->assertOk();
        Mail::assertQueued(NotificationMail::class,
            fn ($mail) => $mail->hasTo('booker@example.com')
                && str_contains($mail->subjectLine, 'rescheduled'));

        $this->withHeaders($admin)->patchJson('/api/v1/admissions/tours/' . $tour->id, [
            'status' => 'cancelled',
        ])->assertOk();
        Mail::assertQueued(NotificationMail::class,
            fn ($mail) => $mail->hasTo('booker@example.com')
                && str_contains($mail->subjectLine, 'cancelled'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'tour.updated', 'model_id' => $tour->id]);
    }

    // ------------------------------------------------------------------
    // 2. Confirmation / acknowledgement emails
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function application_submission_emails_applicant_with_token_link_and_notifies_staff(): void
    {
        $admin = $this->makeUser('school_admin');
        $payload = $this->applicationPayload();
        $data = $this->postJson('/api/v1/admissions/applications', $payload)
            ->assertCreated()->json('data');

        Mail::assertQueued(NotificationMail::class, function ($mail) use ($payload, $data) {
            return $mail->hasTo($payload['applicant_email'])
                && str_contains($mail->bodyText, $data['application_number'])
                && str_contains($mail->actionUrl, 'tracking_token=' . $data['tracking_token']);
        });

        $staff = Notification::where('user_id', $admin->id)
            ->where('type', 'application_submitted')->first();
        $this->assertNotNull($staff);
        // The token must never leak into the staff notification.
        $this->assertStringNotContainsString($data['tracking_token'], $staff->body . json_encode($staff->data));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function enquiry_acknowledgement_email_is_queued_to_enquirer(): void
    {
        $this->postJson('/api/v1/contact', [
            'name' => 'Enquirer', 'email' => 'enquirer@example.com',
            'subject' => 'Fees', 'message' => 'How much are fees?',
        ])->assertCreated();

        Mail::assertQueued(NotificationMail::class,
            fn ($mail) => $mail->hasTo('enquirer@example.com')
                && str_contains($mail->subjectLine, 'received your enquiry'));
        $this->assertDatabaseHas('contact_messages', ['email' => 'enquirer@example.com']);
    }

    // ------------------------------------------------------------------
    // 3. Report card + parent receipt detail
    // ------------------------------------------------------------------

    private function seedReportCard(): array
    {
        $session = AcademicSession::where('is_current', true)->first();
        $term = Term::where('is_current', true)->first();
        $class = SchoolClass::create(['name' => 'Primary 9', 'section' => 'A', 'academic_session_id' => $session->id]);
        [$parentUser, $parent, $child] = $this->makeParentWithChild(['class_id' => $class->id]);
        $classmate = $this->makeStudent(['class_id' => $class->id, 'first_name' => 'Grace']);
        $maths = Subject::create(['name' => 'Mathematics', 'class_id' => $class->id]);
        $english = Subject::create(['name' => 'English', 'class_id' => $class->id]);

        foreach ([[$child, $maths, 80], [$child, $english, 60], [$classmate, $maths, 50], [$classmate, $english, 50]] as [$student, $subject, $score]) {
            Result::create([
                'student_id' => $student->id, 'subject_id' => $subject->id, 'term_id' => $term->id,
                'academic_session_id' => $session->id, 'score' => $score, 'max_score' => 100,
                'grade' => Result::gradeFor($score, 100), 'published_at' => now(),
            ]);
        }
        // Unpublished result must not count.
        Result::create([
            'student_id' => $child->id, 'subject_id' => Subject::create(['name' => 'Art'])->id,
            'term_id' => $term->id, 'score' => 10, 'max_score' => 100, 'grade' => 'F',
            'published_at' => null,
        ]);
        Attendance::create(['student_id' => $child->id, 'class_id' => $class->id,
            'date' => $term->start_date->addDays(2)->toDateString(), 'status' => 'present', 'term_id' => $term->id]);
        Attendance::create(['student_id' => $child->id, 'class_id' => $class->id,
            'date' => $term->start_date->addDays(3)->toDateString(), 'status' => 'absent', 'term_id' => $term->id]);

        return [$parentUser, $child, $classmate, $term, $session, $class];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_report_card_has_subjects_average_position_and_attendance(): void
    {
        [$parentUser, $child, , $term] = $this->seedReportCard();

        $data = $this->withHeaders($this->headers($parentUser))
            ->getJson('/api/v1/parent/children/' . $child->id . '/report-card?term_id=' . $term->id)
            ->assertOk()->json('data');

        $this->assertCount(2, $data['subjects']);
        $this->assertEquals(70.0, $data['summary']['average_percentage']);
        $this->assertSame(1, $data['summary']['class_position']);
        $this->assertSame(2, $data['summary']['class_size']);
        $this->assertEquals(60.0, $data['summary']['class_average_percentage']);
        $this->assertSame(2, $data['attendance']['total_marked']);
        $this->assertEquals(50.0, $data['attendance']['attendance_percentage']);
        $this->assertSame($term->name, $data['term']['name']);
        $this->assertNotNull($data['session']['name']);
        $this->assertSame('Primary 9 A', $data['class']['label']);

        // Another family's child: 404.
        [$otherParent] = $this->makeParentWithChild();
        $this->withHeaders($this->headers($otherParent))
            ->getJson('/api/v1/parent/children/' . $child->id . '/report-card')
            ->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_report_card_is_own_data_only(): void
    {
        [, $child, , $term] = $this->seedReportCard();
        $studentUser = $this->makeUser('student');
        $child->update(['user_id' => $studentUser->id]);

        $data = $this->withHeaders($this->headers($studentUser))
            ->getJson('/api/v1/student/report-card?term_id=' . $term->id)
            ->assertOk()->json('data');
        $this->assertSame($child->id, $data['student']['id']);
        $this->assertEquals(70.0, $data['summary']['average_percentage']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_receipt_detail_is_ownership_scoped(): void
    {
        [$parentUser, , $child] = $this->makeParentWithChild();
        $invoice = Invoice::create([
            'student_id' => $child->id, 'kind' => 'school_fee', 'description' => 'Tuition',
            'amount' => 50000, 'paid_amount' => 50000, 'status' => 'paid', 'generated_at' => now(),
        ]);
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'user_id' => $parentUser->id,
            'amount' => 50000, 'currency' => 'NGN', 'gateway' => 'paystack',
            'gateway_reference' => 'ref-' . Str::random(8), 'status' => 'successful',
            'paid_at' => now(),
        ]);
        $receipt = Receipt::create([
            'payment_id' => $payment->id, 'receipt_number' => 'RCT-' . Str::random(8),
            'amount' => 50000, 'issued_at' => now(),
        ]);

        $this->withHeaders($this->headers($parentUser))
            ->getJson('/api/v1/parent/receipts/' . $receipt->id)
            ->assertOk()
            ->assertJsonPath('data.receipt_number', $receipt->receipt_number)
            ->assertJsonPath('data.status', 'valid')
            ->assertJsonPath('data.description', 'Tuition');

        [$otherParent] = $this->makeParentWithChild();
        $this->withHeaders($this->headers($otherParent))
            ->getJson('/api/v1/parent/receipts/' . $receipt->id)
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // 4. Admission letter
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admission_letter_uses_decision_date_placeholders_session_and_next_steps(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $class = SchoolClass::where('name', 'Primary 4')->first();
        SchoolSetting::current()->update([
            'admission_letter_body' => 'Dear {applicant_name}, {child_name} ({application_number}) '
                . 'is offered {class} for {session}, {term}. Confirm by {acceptance_deadline}.',
            'admission_acceptance_deadline_days' => 10,
        ]);

        $data = $this->postJson('/api/v1/admissions/applications',
            $this->applicationPayload(['desired_class_id' => $class->id]))
            ->assertCreated()->json('data');

        $this->withHeaders($admin)
            ->patchJson('/api/v1/admissions/applications/' . $data['id'] . '/status', ['status' => 'approved'])
            ->assertOk();

        $application = Application::find($data['id']);
        $this->assertNotNull($application->decided_at);
        $decided = $application->decided_at->format('j F Y');
        $deadline = $application->decided_at->copy()->addDays(10)->format('j F Y');

        $letter = $this->withHeaders($admin)
            ->get('/api/v1/admissions/applications/' . $data['id'] . '/letter')
            ->assertOk()->getContent();

        $this->assertStringContainsString('Adaeze Okafor (' . $data['application_number'] . ')', $letter);
        $this->assertStringContainsString('Primary 4 A', $letter);
        $this->assertStringContainsString('2025/2026', $letter);
        $this->assertStringContainsString('First Term', $letter);
        $this->assertStringContainsString('Confirm by ' . $deadline, $letter);
        $this->assertStringContainsString('<p>' . $decided . '</p>', $letter);
        $this->assertStringContainsString('Next steps', $letter);
        $this->assertStringNotContainsString('{child_name}', $letter);
    }

    // ------------------------------------------------------------------
    // 5. Dashboard metrics
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function dashboard_reports_wave2_metrics_and_keeps_old_fields(): void
    {
        $adminUser = $this->makeUser('school_admin');
        $admin = $this->headers($adminUser);
        SchoolTour::create([
            'parent_name' => 'T', 'email' => 't@example.com', 'phone' => '0801',
            'preferred_date' => now()->addDays(2)->toDateString(), 'status' => 'pending',
        ]);
        Application::create([
            'applicant_name' => 'A', 'applicant_email' => 'a@example.com', 'applicant_phone' => '0801',
            'child_name' => 'C', 'child_dob' => '2018-01-01', 'child_gender' => 'male',
            'application_number' => 'APP-' . Str::random(8), 'status' => 'under_review',
        ]);
        $sender = $this->makeUser('parent');
        Message::create([
            'sender_id' => $sender->id, 'recipient_id' => $adminUser->id,
            'subject' => 'Hello', 'body' => 'Hi', 'read_at' => null,
        ]);
        Event::create([
            'title' => 'Open Day', 'event_date' => now()->addDays(7),
            'is_public' => true, 'created_by' => $adminUser->id,
        ]);
        $teacherUser = $this->makeUser('teacher');
        Teacher::create(['user_id' => $teacherUser->id, 'status' => 'active']);
        $student = $this->makeStudent();
        Invoice::create(['student_id' => $student->id, 'kind' => 'school_fee',
            'amount' => 10000, 'paid_amount' => 2500, 'status' => 'partial']);
        Invoice::create(['student_id' => null, 'kind' => 'application_fee',
            'amount' => 5000, 'paid_amount' => 0, 'status' => 'pending']);

        $data = $this->withHeaders($admin)->getJson('/api/v1/admin/dashboard')
            ->assertOk()->json('data');

        $this->assertSame(1, $data['pending_tours']);
        $this->assertSame(1, $data['unread_messages']);
        $this->assertSame(1, $data['upcoming_events_count']);
        $this->assertSame(1, $data['applications_in_queue']);
        $this->assertSame(1, $data['active_teachers']);
        $this->assertSame('7500.00', $data['outstanding_school_fees']);
        $this->assertSame('5000.00', $data['outstanding_application_fees']);
        $this->assertSame('12500.00', $data['outstanding_fees']);
        // Seeded current term has dates, so the current-term figure is
        // the non-null one of the pair.
        $this->assertNotNull($data['fees_collected_current_term']);
        $this->assertNull($data['fees_collected_30d']);
        $this->assertArrayHasKey('new_enquiries', $data);
        $this->assertArrayHasKey('total_students', $data);
        $this->assertArrayHasKey('attendance_today', $data);
    }

    // ------------------------------------------------------------------
    // 6. Bulk invoices / promotion / CSV import
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function bulk_invoices_are_idempotent_and_report_created_and_skipped(): void
    {
        $finance = $this->headers($this->makeUser('finance_officer'));
        $class = SchoolClass::create(['name' => 'Bulk Class', 'section' => 'A']);
        [$parentUser, , $childA] = $this->makeParentWithChild(['class_id' => $class->id]);
        $childB = $this->makeStudent(['class_id' => $class->id, 'first_name' => 'Bola']);
        $this->makeStudent(['class_id' => $class->id, 'first_name' => 'Withdrawn', 'status' => 'withdrawn']);
        $fee = FeeStructure::create([
            'class_id' => $class->id, 'name' => 'Tuition', 'amount' => 75000,
            'due_date' => now()->addDays(14)->toDateString(),
        ]);

        $first = $this->withHeaders($finance)->postJson('/api/v1/admin/invoices/bulk', [
            'class_id' => $class->id, 'fee_structure_id' => $fee->id,
        ])->assertCreated()->json('data');
        $this->assertSame(2, $first['created_count']);
        $this->assertSame(0, $first['skipped_count']);
        $this->assertSame(1, Notification::where('user_id', $parentUser->id)
            ->where('type', 'invoice_issued')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoices.bulk_created']);

        $second = $this->withHeaders($finance)->postJson('/api/v1/admin/invoices/bulk', [
            'class_id' => $class->id, 'fee_structure_id' => $fee->id,
        ])->assertOk()->json('data');
        $this->assertSame(0, $second['created_count']);
        $this->assertSame(2, $second['skipped_count']);
        $this->assertSame('already_invoiced', $second['skipped'][0]['reason']);
        $this->assertSame(2, Invoice::where('fee_structure_id', $fee->id)->count());
        $this->assertNotNull($childA);
        $this->assertNotNull($childB);

        // Admissions officers cannot bulk-invoice.
        $this->withHeaders($this->headers($this->makeUser('admissions_officer')))
            ->postJson('/api/v1/admin/invoices/bulk', [
                'class_id' => $class->id, 'fee_structure_id' => $fee->id,
            ])->assertForbidden();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function class_promotion_preview_move_capacity_guard_and_idempotency(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $source = SchoolClass::create(['name' => 'Promo Source', 'section' => 'A']);
        $target = SchoolClass::create(['name' => 'Promo Target', 'section' => 'A', 'capacity' => 1]);
        $one = $this->makeStudent(['class_id' => $source->id, 'first_name' => 'One']);
        $two = $this->makeStudent(['class_id' => $source->id, 'first_name' => 'Two']);

        // Same class guard.
        $this->withHeaders($admin)->postJson('/api/v1/admin/classes/' . $source->id . '/promote', [
            'target_class_id' => $source->id,
        ])->assertUnprocessable();

        // Preview: both eligible, capacity would be exceeded, no mutation.
        $preview = $this->withHeaders($admin)
            ->postJson('/api/v1/admin/classes/' . $source->id . '/promote/preview', [
                'target_class_id' => $target->id,
            ])->assertOk()->json('data');
        $this->assertSame(2, $preview['eligible_count']);
        $this->assertTrue($preview['would_exceed_capacity']);
        $this->assertSame($source->id, $one->fresh()->class_id);

        // Full move refused while capacity is 1.
        $this->withHeaders($admin)->postJson('/api/v1/admin/classes/' . $source->id . '/promote', [
            'target_class_id' => $target->id,
        ])->assertUnprocessable();
        $this->assertSame($source->id, $one->fresh()->class_id);

        // Subset move works; re-running reports already-in-target.
        $moved = $this->withHeaders($admin)->postJson('/api/v1/admin/classes/' . $source->id . '/promote', [
            'target_class_id' => $target->id, 'student_ids' => [$one->id],
        ])->assertOk()->json('data');
        $this->assertSame(1, $moved['moved_count']);
        $this->assertSame($target->id, $one->fresh()->class_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'class.promoted', 'model_id' => $source->id]);

        $again = $this->withHeaders($admin)->postJson('/api/v1/admin/classes/' . $source->id . '/promote', [
            'target_class_id' => $target->id, 'student_ids' => [$one->id],
        ])->assertOk()->json('data');
        $this->assertSame(0, $again['moved_count']);
        $this->assertSame('already_in_target_class', $again['skipped'][0]['reason']);
        $this->assertSame($source->id, $two->fresh()->class_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function csv_import_dry_run_row_errors_atomic_and_parent_link(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $class = SchoolClass::create(['name' => 'Import Class', 'section' => 'A']);
        $csv = "first_name,last_name,date_of_birth,gender,parent_email,parent_name\n"
            . "Chidi,Okafor,2017-03-04,male,newparent@example.com,New Parent\n"
            . "Funmi,Ade,04/05/2018,female,,\n";
        $file = UploadedFile::fake()->createWithContent('students.csv', $csv);

        $dry = $this->withHeaders($admin)->post('/api/v1/admin/students/import', [
            'file' => $file, 'dry_run' => true, 'class_id' => $class->id,
        ], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame(2, $dry['would_create']);
        $this->assertSame(0, Student::where('class_id', $class->id)->count());

        $badCsv = "first_name,last_name,date_of_birth,gender\n"
            . "Good,Row,2017-01-01,male\n"
            . "Bad,Row,not-a-date,unknown\n";
        $bad = $this->withHeaders($admin)->post('/api/v1/admin/students/import', [
            'file' => UploadedFile::fake()->createWithContent('bad.csv', $badCsv),
            'class_id' => $class->id,
        ], ['Accept' => 'application/json'])->assertUnprocessable()->json('data');
        $this->assertSame(1, $bad['error_rows']);
        $this->assertSame(3, $bad['errors'][0]['row']);
        // Atomic: the good row was not imported either.
        $this->assertSame(0, Student::where('class_id', $class->id)->count());

        $done = $this->withHeaders($admin)->post('/api/v1/admin/students/import', [
            'file' => UploadedFile::fake()->createWithContent('students.csv', $csv),
            'class_id' => $class->id,
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->assertSame(2, $done['created_count']);
        $this->assertSame(1, $done['parents_created']);
        $chidi = Student::where('first_name', 'Chidi')->first();
        $this->assertNotNull($chidi->parent_id);
        $this->assertSame('newparent@example.com', $chidi->parent->user->email);
        $this->assertDatabaseHas('audit_logs', ['action' => 'students.imported']);
    }

    // ------------------------------------------------------------------
    // 7. Capped lists: search + pagination, legacy default unchanged
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function capped_lists_search_and_paginate_with_legacy_default(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        foreach (['Alpha Notice', 'Beta Notice', 'Gamma Notice'] as $title) {
            \App\Models\Announcement::create([
                'title' => $title, 'content' => 'Body', 'audience' => 'all',
                'is_published' => false,
            ]);
        }

        // Legacy shape: plain array.
        $legacy = $this->withHeaders($admin)->getJson('/api/v1/admin/announcements')
            ->assertOk()->json('data');
        $this->assertIsArray($legacy);
        $this->assertArrayNotHasKey('total', $legacy);

        // Search narrows in legacy mode too.
        $searched = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/announcements?search=beta')->assertOk()->json('data');
        $this->assertCount(1, $searched);
        $this->assertSame('Beta Notice', $searched[0]['title']);

        // Pagination opt-in: paginator shape.
        $page = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/announcements?per_page=2&page=2')->assertOk()->json('data');
        $this->assertSame(3, $page['total']);
        $this->assertSame(2, $page['current_page']);
        $this->assertCount(1, $page['data']);

        // Spot-check the other capped lists accept search+pagination.
        Event::create(['title' => 'Sports Day', 'event_date' => now()->addDays(3), 'is_public' => true]);
        $events = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/events?search=sports&per_page=10')->assertOk()->json('data');
        $this->assertSame(1, $events['total']);

        News::create(['title' => 'Exam Results Out', 'slug' => 'exam-results-out',
            'content' => 'x', 'is_published' => true, 'published_at' => now()]);
        $news = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/news?search=exam&per_page=10')->assertOk()->json('data');
        $this->assertSame(1, $news['total']);

        $classes = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/classes?search=Primary 1&per_page=5')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $classes['total']);

        $officer = $this->makeUser('finance_officer', ['name' => 'Findable Officer']);
        $officers = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/officers?search=findable&per_page=5')->assertOk()->json('data');
        $this->assertSame(1, $officers['total']);
        $this->assertSame($officer->id, $officers['data'][0]['id']);

        $sessions = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/academic-sessions?search=2025&per_page=5')->assertOk()->json('data');
        $this->assertSame(1, $sessions['total']);

        $subjects = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/subjects?per_page=5')->assertOk()->json('data');
        $this->assertArrayHasKey('total', $subjects);

        $assignments = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/assignments?search=nothing&per_page=5')->assertOk();
        $assignments->assertJsonPath('data.total', 0);

        $messages = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/messages?search=nothing&per_page=5')->assertOk();
        $messages->assertJsonPath('data.total', 0);

        $timetable = $this->withHeaders($admin)
            ->getJson('/api/v1/admin/timetable?search=nothing&per_page=5')->assertOk();
        $timetable->assertJsonPath('data.entries.total', 0);
        $timetable->assertJsonStructure(['data' => ['classes', 'subjects', 'teachers']]);
    }

    // ------------------------------------------------------------------
    // 8. Notification gaps
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function announcement_all_and_class_audiences_include_students_and_class_teacher(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $teacherUser = $this->makeUser('teacher');
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Notice Class', 'section' => 'A', 'teacher_id' => $teacher->id]);
        $studentUser = $this->makeUser('student');
        [$parentUser, , $child] = $this->makeParentWithChild(['class_id' => $class->id]);
        $child->update(['user_id' => $studentUser->id]);

        $all = $this->withHeaders($admin)->postJson('/api/v1/admin/announcements', [
            'title' => 'All Notice', 'content' => 'Hello everyone', 'audience' => 'all',
            'is_published' => true,
        ])->assertCreated()->json('data');
        // Fan-out runs via queued job; sync queue in tests.
        foreach ([$studentUser, $parentUser, $teacherUser] as $user) {
            $this->assertSame(1, Notification::where('user_id', $user->id)
                ->where('type', 'announcement')
                ->where('dedupe_key', 'announcement:' . $all['id'])->count(),
                'user ' . $user->id . ' should be notified');
        }

        $classNotice = $this->withHeaders($admin)->postJson('/api/v1/admin/announcements', [
            'title' => 'Class Notice', 'content' => 'Class only', 'audience' => 'class',
            'class_id' => $class->id, 'is_published' => true,
        ])->assertCreated()->json('data');
        foreach ([$studentUser, $parentUser, $teacherUser] as $user) {
            $this->assertSame(1, Notification::where('user_id', $user->id)
                ->where('dedupe_key', 'announcement:' . $classNotice['id'])->count());
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function schedule_cancel_and_no_show_notify_applicant(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $application = Application::create([
            'applicant_name' => 'Sched Parent', 'applicant_email' => 'sched@example.com',
            'applicant_phone' => '0801', 'child_name' => 'Sched Child',
            'child_dob' => '2018-01-01', 'child_gender' => 'female',
            'application_number' => 'APP-' . Str::random(8), 'status' => 'exam_scheduled',
        ]);
        $slot = \App\Models\AdmissionSlot::create([
            'type' => 'exam', 'starts_at' => now()->addDays(3), 'venue' => 'Hall',
            'capacity' => 10, 'status' => 'active',
        ]);
        $assignment = \App\Models\ApplicationScheduleAssignment::create([
            'application_id' => $application->id, 'slot_id' => $slot->id,
            'status' => 'assigned', 'assigned_at' => now(),
        ]);

        $this->withHeaders($admin)
            ->patchJson('/api/v1/admissions/schedule-assignments/' . $assignment->id, ['status' => 'no_show'])
            ->assertOk();
        Mail::assertQueued(NotificationMail::class,
            fn ($mail) => $mail->hasTo('sched@example.com')
                && str_contains($mail->subjectLine, 'no-show'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function results_publish_and_attendance_absent_and_document_upload_notify_family(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $term = Term::where('is_current', true)->first();
        $class = SchoolClass::create(['name' => 'Notify Class', 'section' => 'A']);
        [$parentUser, , $child] = $this->makeParentWithChild(['class_id' => $class->id]);
        $subject = Subject::create(['name' => 'Biology', 'class_id' => $class->id]);
        $result = Result::create([
            'student_id' => $child->id, 'subject_id' => $subject->id, 'term_id' => $term->id,
            'score' => 75, 'max_score' => 100, 'grade' => 'A', 'published_at' => null,
        ]);

        $this->withHeaders($admin)->postJson('/api/v1/admin/results/' . $result->id . '/publish')
            ->assertOk();
        $this->assertSame(1, Notification::where('user_id', $parentUser->id)
            ->where('type', 'results_published')->count());

        $today = now()->toDateString();
        $payload = ['class_id' => $class->id, 'date' => $today,
            'records' => [['student_id' => $child->id, 'status' => 'absent']]];
        $this->withHeaders($admin)->postJson('/api/v1/admin/attendance/mark', $payload)->assertOk();
        // Re-marking the same day does not re-notify (per-day dedupe).
        $this->withHeaders($admin)->postJson('/api/v1/admin/attendance/mark', $payload)->assertOk();
        $this->assertSame(1, Notification::where('user_id', $parentUser->id)
            ->where('type', 'attendance_absent')->count());

        $this->withHeaders($admin)->post('/api/v1/admin/documents', [
            'file' => UploadedFile::fake()->create('report.pdf', 50, 'application/pdf'),
            'title' => 'Term Report', 'student_id' => $child->id,
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(1, Notification::where('user_id', $parentUser->id)
            ->where('type', 'document_uploaded')->count());
    }

    // ------------------------------------------------------------------
    // 9. Validation
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function child_dob_age_sanity_and_duplicate_active_application_guard(): void
    {
        foreach ([now()->addDay()->toDateString(), now()->subYears(1)->toDateString(),
                  now()->subYears(30)->toDateString()] as $dob) {
            $this->postJson('/api/v1/admissions/applications',
                $this->applicationPayload(['child_dob' => $dob]))
                ->assertUnprocessable()->assertJsonValidationErrors('child_dob');
        }

        $payload = $this->applicationPayload();
        $this->postJson('/api/v1/admissions/applications', $payload)->assertCreated();
        // Same email + child name (different case) + DOB: duplicate.
        $dup = $this->postJson('/api/v1/admissions/applications', array_merge($payload, [
            'child_name' => strtoupper($payload['child_name']),
        ]))->assertUnprocessable();
        $this->assertStringContainsString('already exists', $dup->json('errors.child_name.0'));

        // After rejection, re-applying is allowed.
        Application::where('applicant_email', $payload['applicant_email'])
            ->update(['status' => 'rejected']);
        $this->postJson('/api/v1/admissions/applications', $payload)->assertCreated();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function timetable_teacher_double_booking_is_rejected(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $teacherUser = $this->makeUser('teacher');
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'status' => 'active']);
        $classA = SchoolClass::create(['name' => 'TT A', 'section' => 'A']);
        $classB = SchoolClass::create(['name' => 'TT B', 'section' => 'A']);
        $subject = Subject::create(['name' => 'Chemistry']);

        $this->withHeaders($admin)->postJson('/api/v1/admin/timetable', [
            'class_id' => $classA->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
            'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00',
        ])->assertCreated();

        $this->withHeaders($admin)->postJson('/api/v1/admin/timetable', [
            'class_id' => $classB->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
            'day_of_week' => 1, 'start_time' => '09:30', 'end_time' => '10:30',
        ])->assertUnprocessable()->assertJsonValidationErrors('teacher_id');

        // Back-to-back is fine.
        $this->withHeaders($admin)->postJson('/api/v1/admin/timetable', [
            'class_id' => $classB->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
            'day_of_week' => 1, 'start_time' => '10:00', 'end_time' => '11:00',
        ])->assertCreated();
    }

    // ------------------------------------------------------------------
    // 10. Health / public calendar / news limit / caching
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function health_reports_operations_without_failing_on_queue_depth(): void
    {
        Cache::put('scheduler:heartbeat', now()->toIso8601String(), now()->addMinutes(10));
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'boom', 'failed_at' => now(),
        ]);

        $health = $this->getJson('/api/v1/health')->assertOk();
        $health->assertJsonPath('status', 'ok')
            ->assertJsonPath('operations.scheduler.status', 'ok')
            ->assertJsonPath('operations.failed_jobs.last_24h', 1)
            ->assertJsonPath('operations.failed_jobs.status', 'degraded')
            ->assertJsonStructure(['operations' => [
                'queue' => ['connection', 'depth', 'status'],
                'disk' => ['free_percent', 'status'],
            ]]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function public_calendar_news_limit_and_cache_headers(): void
    {
        $admin = $this->makeUser('school_admin');
        Event::create(['title' => 'Public Open Day', 'event_date' => now()->addDays(5),
            'is_public' => true, 'created_by' => $admin->id]);
        Event::create(['title' => 'Internal Meeting', 'event_date' => now()->addDays(5),
            'is_public' => false, 'created_by' => $admin->id]);

        $calendar = $this->getJson('/api/v1/calendar')->assertOk();
        $calendar->assertHeader('Cache-Control', 'max-age=60, public');
        $titles = collect($calendar->json('data.events'))->pluck('title');
        $this->assertContains('Public Open Day', $titles);
        $this->assertNotContains('Internal Meeting', $titles);
        $this->assertNotEmpty($calendar->json('data.terms'));
        $this->assertNotEmpty($calendar->json('data.sessions'));

        for ($i = 1; $i <= 25; $i++) {
            News::create(['title' => 'Story ' . $i, 'slug' => 'story-' . $i,
                'content' => 'x', 'is_published' => true, 'published_at' => now()->subMinutes($i)]);
        }
        $default = $this->getJson('/api/v1/news')->assertOk();
        $this->assertCount(20, $default->json('data'));
        $default->assertHeader('Cache-Control', 'max-age=60, public');
        $this->assertCount(25, $this->getJson('/api/v1/news?limit=100')->assertOk()->json('data'));
        $this->assertCount(25, $this->getJson('/api/v1/news?limit=500')->assertOk()->json('data'));

        $this->getJson('/api/v1/settings/school')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public');
        $this->getJson('/api/v1/testimonials')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function settings_response_is_cached_and_invalidated_on_update(): void
    {
        $admin = $this->headers($this->makeUser('school_admin'));
        $this->getJson('/api/v1/settings/school')->assertOk();
        $this->assertTrue(Cache::has('settings:school:public'));

        // Direct DB change is not visible until invalidation...
        SchoolSetting::current()->update(['school_name' => 'Renamed School']);
        $this->getJson('/api/v1/settings/school')->assertOk()
            ->assertJsonPath('data.school_name', 'SchoolName');

        // ...but the admin update path invalidates immediately.
        $this->withHeaders($admin)->putJson('/api/v1/admin/settings/school', [
            'school_name' => 'Renamed School',
        ])->assertOk();
        $this->getJson('/api/v1/settings/school')->assertOk()
            ->assertJsonPath('data.school_name', 'Renamed School');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function bulk_invoice_dry_run_previews_without_writing(): void
    {
        $finance = $this->headers($this->makeUser('finance_officer'));
        $class = SchoolClass::create(['name' => 'Dry Run Class', 'section' => 'A']);
        $this->makeStudent(['class_id' => $class->id]);
        $this->makeStudent(['class_id' => $class->id, 'first_name' => 'Bola']);
        $fee = FeeStructure::create([
            'class_id' => $class->id, 'name' => 'Tuition', 'amount' => 50000,
            'due_date' => now()->addDays(14)->toDateString(),
        ]);

        $preview = $this->withHeaders($finance)->postJson('/api/v1/admin/invoices/bulk', [
            'class_id' => $class->id, 'fee_structure_id' => $fee->id, 'dry_run' => true,
        ])->assertOk()->json('data');
        $this->assertTrue($preview['dry_run']);
        $this->assertSame(2, $preview['would_create_count']);
        $this->assertSame('100000.00', $preview['total_amount']);
        $this->assertSame(0, Invoice::where('fee_structure_id', $fee->id)->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'invoices.bulk_created']);
    }
}

<?php

namespace App\Features\Admissions\Services;

use App\Features\Auth\Services\AuthService;
use App\Features\Notifications\Services\NotificationService;
use App\Mail\ApplicantMessageMail;
use App\Models\Application;
use App\Models\ApplicationCommunication;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ParentModel;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Admissions completion logic (PRD Phase 7).
 *
 * Flow chosen (standard): submit application -> pay application fee
 * (when the school enables one) -> review / exam / interview ->
 * decision -> admission letter -> enrollment conversion. The fee is
 * snapshotted onto a normal invoice at submission; changing the
 * configured fee afterwards never reprices an existing application,
 * and applications submitted while no fee was configured never
 * suddenly owe one. Review-stage transitions (under_review,
 * exam/interview scheduled, approved) are blocked while a required
 * fee is unpaid, so the fee cannot be bypassed by simply proceeding.
 */
class AdmissionsService
{
    /**
     * Canonical grade ladder offered on the apply form when the
     * school has not created class rows yet (or in addition to
     * them). Stored as desired_class_name; conversion matches it
     * back to a class row by name when one exists by then.
     */
    public const GRADE_OPTIONS = [
        'Nursery 1', 'Nursery 2', 'Reception',
        'Primary 1', 'Primary 2', 'Primary 3', 'Primary 4', 'Primary 5', 'Primary 6',
        'JSS 1', 'JSS 2', 'JSS 3',
        'SSS 1', 'SSS 2', 'SSS 3',
    ];

    /** Statuses that require the application fee to be settled first. */
    public const FEE_GATED_STATUSES = [
        'under_review', 'exam_scheduled', 'interview_scheduled', 'approved',
    ];

    // ------------------------------------------------------------------
    // Tracking credentials
    // ------------------------------------------------------------------

    /** Plain tracking token (shown once); only its hash is stored. */
    public function newTrackingToken(): string
    {
        return Str::random(48);
    }

    public function hashTrackingToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Authenticate an applicant by application number plus tracking
     * token and/or applicant email (the pre-existing tracking pair).
     * When both token and email are supplied, both must match. Any
     * mismatch is indistinguishable from "not found".
     */
    public function authenticateTracking(?string $number, ?string $email, ?string $token): ?Application
    {
        $number = trim((string) $number);
        $email = strtolower(trim((string) $email));
        $token = trim((string) $token);

        if ($number === '' || ($email === '' && $token === '')) {
            return null;
        }

        $application = Application::where('application_number', $number)->first();
        if (!$application) {
            return null;
        }

        if ($token !== '') {
            if (!$application->tracking_token_hash
                || !hash_equals($application->tracking_token_hash, $this->hashTrackingToken($token))) {
                return null;
            }
        }
        if ($email !== '' && strtolower(trim((string) $application->applicant_email)) !== $email) {
            return null;
        }

        return $application;
    }

    // ------------------------------------------------------------------
    // Application fee
    // ------------------------------------------------------------------

    /**
     * Create the application-fee invoice if a fee is configured.
     * Idempotent: an existing fee invoice is returned untouched.
     */
    public function ensureFeeInvoice(Application $application): ?Invoice
    {
        $existing = $application->feeInvoice()->first();
        if ($existing) {
            return $existing;
        }

        $kobo = SchoolSetting::current()->applicationFeeKobo();
        if ($kobo <= 0) {
            return null;
        }

        return Invoice::create([
            'student_id' => null,
            'application_id' => $application->id,
            'kind' => 'application_fee',
            'description' => 'Application fee for ' . $application->application_number,
            'amount' => number_format($kobo / 100, 2, '.', ''),
            'paid_amount' => '0.00',
            'status' => 'pending',
            'generated_at' => now(),
        ]);
    }

    /** @return array{required: bool, status: string, invoice_id: ?int, amount: ?string, paid_amount: ?string, balance: ?string, paid_at: ?string} */
    public function feeStatus(Application $application): array
    {
        $invoice = $application->relationLoaded('feeInvoice')
            ? $application->feeInvoice
            : $application->feeInvoice()->first();

        if (!$invoice) {
            return [
                'required' => false,
                'status' => 'not_required',
                'invoice_id' => null,
                'amount' => null,
                'paid_amount' => null,
                'balance' => null,
                'paid_at' => null,
            ];
        }

        $balance = $invoice->balanceKobo();
        $paidKobo = (int) round(((float) ($invoice->paid_amount ?? 0)) * 100);

        return [
            'required' => true,
            'status' => $balance <= 0 ? 'paid' : ($paidKobo > 0 ? 'partial' : 'unpaid'),
            'invoice_id' => $invoice->id,
            'amount' => number_format((float) $invoice->amount, 2, '.', ''),
            'paid_amount' => number_format((float) ($invoice->paid_amount ?? 0), 2, '.', ''),
            'balance' => $invoice->balance,
            'paid_at' => $invoice->paid_at?->toIso8601String(),
        ];
    }

    public function feeSettled(Application $application): bool
    {
        return in_array($this->feeStatus($application)['status'], ['not_required', 'paid'], true);
    }

    // ------------------------------------------------------------------
    // Presentation / filtering
    // ------------------------------------------------------------------

    public function present(Application $application, bool $admin = false): array
    {
        $application->loadMissing(['desiredClass', 'feeInvoice', 'scheduleAssignments.slot']);

        $data = [
            'id' => $application->id,
            'application_number' => $application->application_number,
            'child_name' => $application->child_name,
            'child_dob' => $application->child_dob?->format('Y-m-d'),
            'child_gender' => $application->child_gender,
            'desired_class_id' => $application->desired_class_id,
            'desired_class' => $application->desiredClass ? [
                'id' => $application->desiredClass->id,
                'name' => $application->desiredClass->name,
                'section' => $application->desiredClass->section,
            ] : null,
            'desired_class_name' => $application->desired_class_name,
            // Documents the applicant has uploaded (metadata only;
            // file_path is hidden on the model). Shown on the
            // tracking page and in admin review alike.
            'documents' => $application->relationLoaded('documents')
                ? $application->documents->values()->all()
                : $application->documents()->latest()->get()->values()->all(),
            'status' => $application->status,
            'decision' => $application->decision,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'fee' => $this->feeStatus($application),
            'schedule' => $application->scheduleAssignments
                ->where('status', '!=', 'cancelled')
                ->sortBy(fn ($a) => $a->slot?->starts_at)
                ->map(fn ($a) => $this->presentAssignment($a))
                ->values()
                ->all(),
            'letter_available' => $application->isAccepted(),
            'decided_at' => $application->decided_at?->toIso8601String(),
            'enrolled_student_id' => $application->enrolled_student_id,
            'enrolled_at' => $application->enrolled_at?->toIso8601String(),
        ];

        if ($admin) {
            $data += [
                'applicant_name' => $application->applicant_name,
                'applicant_email' => $application->applicant_email,
                'applicant_phone' => $application->applicant_phone,
                'applicant_address' => $application->applicant_address,
                'current_school' => $application->current_school,
                'interested_subject' => $application->interested_subject,
                'decision_notes' => $application->decision_notes,
                'reviewed_by' => $application->reviewed_by,
                'reviewed_at' => $application->reviewed_at?->toIso8601String(),
                'converted_by' => $application->converted_by,
                'created_at' => $application->created_at?->toIso8601String(),
                'updated_at' => $application->updated_at?->toIso8601String(),
            ];
        }

        return $data;
    }

    public function presentAssignment($assignment): array
    {
        $slot = $assignment->slot;

        return [
            'id' => $assignment->id,
            'application_id' => $assignment->application_id,
            'slot_id' => $assignment->slot_id,
            'status' => $assignment->status,
            'type' => $slot?->type,
            'title' => $slot?->title,
            'starts_at' => $slot?->starts_at?->toIso8601String(),
            'ends_at' => $slot?->ends_at?->toIso8601String(),
            'venue' => $slot?->venue,
            'notes' => $assignment->notes,
            'assigned_at' => $assignment->assigned_at?->toIso8601String(),
        ];
    }

    public function presentSlot($slot): array
    {
        $taken = isset($slot->seats_taken)
            ? (int) $slot->seats_taken
            : $slot->seatsTaken();

        return [
            'id' => $slot->id,
            'type' => $slot->type,
            'title' => $slot->title,
            'starts_at' => $slot->starts_at?->toIso8601String(),
            'ends_at' => $slot->ends_at?->toIso8601String(),
            'venue' => $slot->venue,
            'capacity' => (int) $slot->capacity,
            'seats_taken' => $taken,
            'seats_available' => max(0, (int) $slot->capacity - $taken),
            'status' => $slot->status,
            'notes' => $slot->notes,
            'created_by' => $slot->created_by,
            'created_at' => $slot->created_at?->toIso8601String(),
        ];
    }

    /**
     * Admin queue / export filters: search (name/email/phone/child/
     * application number), status, desired class, fee state, schedule.
     */
    public function filteredQuery(Request $request): Builder
    {
        $query = Application::query();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('class_id')) {
            $query->where('desired_class_id', (int) $request->query('class_id'));
        }
        if ($request->filled('search')) {
            // '!' as the LIKE escape char: a backslash escape breaks
            // PDO-pgsql placeholder parsing.
            $term = '%' . addcslashes(strtolower(trim((string) $request->query('search'))), '%_!') . '%';
            $query->where(function ($q) use ($term) {
                foreach (['applicant_name', 'applicant_email', 'applicant_phone', 'child_name', 'application_number'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
                }
            });
        }
        if ($request->filled('fee')) {
            match ($request->query('fee')) {
                'paid' => $query->whereHas('feeInvoice', fn ($q) => $q
                    ->whereRaw('paid_amount >= amount')->where('amount', '>', 0)),
                'unpaid' => $query->whereHas('feeInvoice', fn ($q) => $q
                    ->whereRaw('COALESCE(paid_amount, 0) < amount')),
                'not_required' => $query->whereDoesntHave('feeInvoice'),
                default => null,
            };
        }
        if ($request->filled('schedule')) {
            $schedule = $request->query('schedule');
            if ($schedule === 'unscheduled') {
                $query->whereDoesntHave('scheduleAssignments', fn ($q) => $q->where('status', 'assigned'));
            } elseif (in_array($schedule, ['scheduled', 'exam', 'interview'], true)) {
                $query->whereHas('scheduleAssignments', function ($q) use ($schedule) {
                    $q->where('status', 'assigned');
                    if ($schedule !== 'scheduled') {
                        $q->whereHas('slot', fn ($s) => $s->where('type', $schedule));
                    }
                });
            }
        }

        return $query;
    }

    /**
     * CSV formula-injection escaping: a cell starting with =, +, -, @
     * (or tab/CR, which some parsers strip before evaluating) is
     * prefixed with an apostrophe so spreadsheets treat it as text.
     */
    public static function csvCell(mixed $value): string
    {
        $value = (string) ($value ?? '');
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }

    // ------------------------------------------------------------------
    // Applicant communication
    // ------------------------------------------------------------------

    /**
     * Record the communication, then queue the mail. The log row is
     * written first so a queue failure still leaves an audit trail
     * (status=failed) instead of a silently lost message.
     */
    public function communicate(
        Application $application,
        ?User $admin,
        string $subject,
        string $body,
        ?string $template = null,
    ): ApplicationCommunication {
        $log = ApplicationCommunication::create([
            'application_id' => $application->id,
            'sent_by' => $admin?->id,
            'channel' => 'email',
            'recipient_email' => $application->applicant_email,
            'subject' => $subject,
            'body' => $body,
            'template' => $template,
            'status' => 'queued',
        ]);

        try {
            Mail::to($application->applicant_email)->queue(new ApplicantMessageMail(
                $subject,
                $body,
                SchoolSetting::current()->school_name,
            ));
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed']);
            Log::error('Applicant communication queue failed', [
                'application_id' => $application->id,
                'communication_id' => $log->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $log->fresh();
    }

    /** Default subject/body for the built-in templates. */
    public function templateMessage(Application $application, string $template): array
    {
        $settings = SchoolSetting::current();
        $school = $settings->school_name;
        $statusLabel = str_replace('_', ' ', $application->status);

        return match ($template) {
            'decision' => $application->isAccepted()
                ? [
                    'subject' => "Admission decision for {$application->child_name} — {$school}",
                    'body' => "Dear {$application->applicant_name},\n\n"
                        . "We are pleased to inform you that {$application->child_name} has been offered a place at {$school} "
                        . "(application {$application->application_number}).\n\n"
                        . "You can download the admission letter from the application tracking page using your application number and tracking token.",
                ]
                : [
                    'subject' => "Admission decision for {$application->child_name} — {$school}",
                    'body' => "Dear {$application->applicant_name},\n\n"
                        . "Thank you for applying to {$school} for {$application->child_name} "
                        . "(application {$application->application_number}). "
                        . "The current decision is: {$statusLabel}. Please contact the school office if you have questions.",
                ],
            'schedule' => [
                'subject' => "Entrance assessment schedule for {$application->child_name} — {$school}",
                'body' => "Dear {$application->applicant_name},\n\n"
                    . "{$application->child_name} has been scheduled for an entrance assessment at {$school}. "
                    . "Please check the application tracking page (application {$application->application_number}) for the date, time and venue.",
            ],
            default => [ // status_change
                'subject' => "Application update for {$application->child_name} — {$school}",
                'body' => "Dear {$application->applicant_name},\n\n"
                    . "The status of application {$application->application_number} for {$application->child_name} "
                    . "is now: {$statusLabel}.\n\n"
                    . "You can track the application at any time with your application number and tracking token.",
            ],
        };
    }

    // ------------------------------------------------------------------
    // Enrollment conversion
    // ------------------------------------------------------------------

    /**
     * Convert an approved application into a student record + parent
     * account. Idempotent: re-running returns the existing records
     * (application row lock + unique students.application_id).
     *
     * @return array{student: Student, parent: ParentModel, user: User, already_enrolled: bool, setup_email_sent: bool}
     *
     * @throws AdmissionsException 422 not approved / email belongs to a non-parent account
     */
    public function convert(Application $application, User $admin, ?int $classId, bool $resendSetup = false, ?string $studentEmail = null): array
    {
        $result = DB::transaction(function () use ($application, $admin, $classId, $studentEmail) {
            $locked = Application::whereKey($application->id)->lockForUpdate()->first() ?? $application;

            $existingStudent = Student::where('application_id', $locked->id)->first()
                ?? ($locked->enrolled_student_id ? Student::find($locked->enrolled_student_id) : null);

            if ($existingStudent) {
                $parent = $existingStudent->parent;
                $user = $parent?->user;
                if ($locked->status !== 'enrolled') {
                    $locked->update([
                        'status' => 'enrolled',
                        'enrolled_student_id' => $existingStudent->id,
                        'enrolled_at' => $locked->enrolled_at ?? now(),
                        'converted_by' => $locked->converted_by ?? $admin->id,
                    ]);
                }

                $studentAccount = null;
                if ($studentEmail) {
                    $studentAccount = app(\App\Features\Students\Services\StudentAccountService::class)
                        ->provision($existingStudent, $studentEmail);
                    $existingStudent = $existingStudent->fresh();
                }

                return [
                    'student' => $existingStudent,
                    'parent' => $parent,
                    'user' => $user,
                    'student_user' => $studentAccount['user'] ?? $existingStudent->user,
                    'created_student_user' => $studentAccount['created'] ?? false,
                    'already_enrolled' => true,
                    'created_user' => false,
                    'application' => $locked->fresh(),
                ];
            }

            if ($locked->status !== 'approved') {
                throw new AdmissionsException(
                    'Only an approved (accepted) application can be converted to enrollment. Current status: '
                    . $locked->status . '.',
                    422,
                );
            }

            // Parent account: reuse an existing parent account for the
            // applicant email; never hijack a staff/student account.
            $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($locked->applicant_email))])->first();
            $createdUser = false;
            if ($user && $user->role !== 'parent') {
                throw new AdmissionsException(
                    'The applicant email already belongs to a ' . $user->role
                    . ' account; resolve that account before converting this application.',
                    422,
                );
            }
            if ($user && $user->isDisabled()) {
                throw new AdmissionsException(
                    'The parent account for the applicant email is disabled; re-enable it before converting.',
                    422,
                );
            }
            if (!$user) {
                $user = User::create([
                    'name' => $locked->applicant_name,
                    'email' => $locked->applicant_email,
                    // Random unusable password; the parent sets their
                    // own via the emailed password-set link. No
                    // plaintext password is ever emailed or returned.
                    'password' => Str::random(64),
                    'role' => 'parent',
                    'email_verified_at' => null,
                ]);
                $createdUser = true;
            }

            $parent = ParentModel::firstOrCreate(
                ['user_id' => $user->id],
                ['phone' => $locked->applicant_phone],
            );
            if (!$parent->phone && $locked->applicant_phone) {
                $parent->update(['phone' => $locked->applicant_phone]);
            }

            $parts = preg_split('/\s+/', trim($locked->child_name)) ?: [];
            $firstName = $parts[0] ?? $locked->child_name;
            $lastName = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : $firstName;
            $effectiveClassId = $classId ?? $locked->desired_class_id;
            if (!$effectiveClassId && $locked->desired_class_name) {
                // The applicant chose a grade by name before class
                // rows existed; adopt a same-named class if the
                // school has created one since (section-less first).
                $effectiveClassId = \App\Models\SchoolClass::query()
                    ->whereRaw('LOWER(name) = ?', [strtolower(trim($locked->desired_class_name))])
                    ->orderByRaw('CASE WHEN section IS NULL OR section = \'\' THEN 0 ELSE 1 END')
                    ->orderBy('id')
                    ->value('id');
            }
            $class = $effectiveClassId ? \App\Models\SchoolClass::find($effectiveClassId) : null;

            $student = Student::create([
                'application_id' => $locked->id,
                'admission_number' => $this->generateAdmissionNumber(),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'date_of_birth' => $locked->child_dob,
                'gender' => $locked->child_gender,
                'class_id' => $effectiveClassId,
                'parent_id' => $parent->id,
                'admission_date' => now()->toDateString(),
                'status' => 'active',
                'academic_session_id' => $class?->academic_session_id,
            ]);

            // Optional student login, provisioned/linked at
            // conversion so students.user_id is set from day one.
            $studentAccount = null;
            if ($studentEmail) {
                $studentAccount = app(\App\Features\Students\Services\StudentAccountService::class)
                    ->provision($student, $studentEmail);
                $student = $student->fresh();
            }

            // Link the fee invoice/payment history to the new student
            // and parent so it appears in the parent portal.
            $feeInvoice = $locked->feeInvoice()->first();
            if ($feeInvoice) {
                if (!$feeInvoice->student_id) {
                    $feeInvoice->update(['student_id' => $student->id]);
                }
                \App\Models\Payment::where('invoice_id', $feeInvoice->id)
                    ->whereNull('user_id')
                    ->update(['user_id' => $user->id]);
            }

            $locked->update([
                'status' => 'enrolled',
                'enrolled_student_id' => $student->id,
                'enrolled_at' => now(),
                'converted_by' => $admin->id,
            ]);

            $this->audit('admissions.enrollment_converted', $locked, $admin->id, [
                'student_id' => $student->id,
                'admission_number' => $student->admission_number,
                'parent_user_id' => $user->id,
                'parent_created' => $createdUser,
                'class_id' => $effectiveClassId,
            ]);

            return [
                'student' => $student,
                'parent' => $parent,
                'user' => $user,
                'student_user' => $studentAccount['user'] ?? null,
                'created_student_user' => $studentAccount['created'] ?? false,
                'already_enrolled' => false,
                'created_user' => $createdUser,
                'application' => $locked->fresh(),
            ];
        });

        // Setup emails after commit: new parent accounts always;
        // existing unverified parents too (they cannot log in yet);
        // an explicit resend covers a lost first email. A plain
        // idempotent re-run sends nothing.
        // In-app enrolled notification for the (new) parent account;
        // the setup email below is the email copy, so no second mail.
        if (!$result['already_enrolled']) {
            app(NotificationService::class)->admissionsStatusChanged(
                $result['application'],
                'approved',
                'enrolled',
                alreadyEmailed: true,
            );
        }

        $setupSent = false;
        $user = $result['user'];
        if ($user && ($result['created_user'] || $resendSetup || !$user->email_verified_at && !$result['already_enrolled'])) {
            app(AuthService::class)->sendAccountSetupEmails($user);
            $setupSent = true;
        }

        $studentUser = $result['student_user'] ?? null;
        if ($studentUser && (($result['created_student_user'] ?? false) || $resendSetup)) {
            app(AuthService::class)->sendAccountSetupEmails($studentUser);
            $setupSent = true;
        }

        return [
            'student' => $result['student'],
            'parent' => $result['parent'],
            'user' => $result['user'],
            'student_user' => $studentUser,
            'already_enrolled' => $result['already_enrolled'],
            'setup_email_sent' => $setupSent,
            'application' => $result['application'],
        ];
    }

    private function generateAdmissionNumber(): string
    {
        $prefix = 'ADM-' . now()->format('Y') . '-';
        $next = Student::where('admission_number', 'like', $prefix . '%')->count() + 1;

        do {
            $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $next++;
        } while (Student::where('admission_number', $candidate)->exists());

        return $candidate;
    }

    // ------------------------------------------------------------------
    // Admission letter (HTML-printable; print to PDF in the browser)
    // ------------------------------------------------------------------

    public function letterHtml(Application $application): string
    {
        $settings = SchoolSetting::current();
        $application->loadMissing('desiredClass');

        $e = fn ($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $primary = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings->brand_primary_color)
            ? $settings->brand_primary_color : '#1d4ed8';
        $secondary = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings->brand_secondary_color)
            ? $settings->brand_secondary_color : '#0f172a';
        $logo = $settings->logo_url
            && preg_match('/^(https?:\/\/|\/)[^\s]+$/i', $settings->logo_url)
            ? '<img src="' . $e($settings->logo_url) . '" alt="" style="max-height:72px;max-width:220px;">'
            : '';
        $className = $application->desiredClass
            ? trim($application->desiredClass->name . ' ' . ($application->desiredClass->section ?? ''))
            : ($application->desired_class_name ?: 'To be confirmed by the school office');

        // Session/term the place is offered for: the desired class's
        // session when linked, else the school's current session/term.
        $session = $application->desiredClass?->academic_session_id
            ? \App\Models\AcademicSession::find($application->desiredClass->academic_session_id)
            : \App\Models\AcademicSession::where('is_current', true)->first();
        $term = \App\Models\Term::where('is_current', true)
            ->when($session, fn ($q) => $q->where('academic_session_id', $session->id))
            ->first()
            ?? \App\Models\Term::where('is_current', true)->first();

        // The letter is dated with the decision date (decided_at,
        // backfilled from updated_at for pre-wave-2 decisions), not
        // the download date.
        $decidedAt = $application->decided_at ?? $application->updated_at ?? now();
        $deadline = $decidedAt->copy()->addDays($settings->acceptanceDeadlineDays());
        $date = $decidedAt->format('j F Y');

        // Custom-body placeholders (substituted before escaping, so
        // substituted values are escaped with the rest of the body):
        // {child_name} {application_number} {class} {session} {term}
        // {acceptance_deadline} {school_name} {applicant_name}
        $placeholders = [
            '{child_name}' => (string) $application->child_name,
            '{application_number}' => (string) $application->application_number,
            '{class}' => $className,
            '{session}' => $session?->name ?? 'To be confirmed by the school office',
            '{term}' => $term?->name ?? 'To be confirmed by the school office',
            '{acceptance_deadline}' => $deadline->format('j F Y'),
            '{school_name}' => (string) $settings->school_name,
            '{applicant_name}' => (string) $application->applicant_name,
        ];
        $body = trim((string) ($settings->admission_letter_body ?? ''));
        if ($body === '') {
            $body = 'We are pleased to offer {child_name} a place at {school_name} '
                . 'in {class} for the {session} academic session ({term}). '
                . 'Please confirm acceptance by {acceptance_deadline} and contact the '
                . 'school office to complete enrollment formalities.';
        }
        $body = strtr($body, $placeholders);

        $extraRows = '';
        if ($session) {
            $extraRows .= '<tr><th>Academic session</th><td>' . $e($session->name) . '</td></tr>';
        }
        if ($term) {
            $extraRows .= '<tr><th>Term</th><td>' . $e($term->name) . '</td></tr>';
        }
        $extraRows .= '<tr><th>Decision date</th><td>' . $e($date) . '</td></tr>'
            . '<tr><th>Acceptance deadline</th><td>' . $e($deadline->format('j F Y')) . '</td></tr>';

        $nextSteps = '<h2 style="font-size:16px;">Next steps</h2><ol style="line-height:1.7;">'
            . '<li>Confirm acceptance of this offer with the school office by '
            . $e($deadline->format('j F Y')) . '.</li>'
            . '<li>Complete enrollment formalities and submit any outstanding documents '
            . 'through the application tracking page or the school office.</li>'
            . ($term?->start_date
                ? '<li>' . $e($term->name) . ' begins on ' . $e($term->start_date->format('j F Y')) . '.</li>'
                : '')
            . '<li>Contact the school office'
            . ($settings->contact_email ? ' at ' . $e($settings->contact_email) : '')
            . ($settings->contact_phone ? ' or ' . $e($settings->contact_phone) : '')
            . ' if you have any questions.</li></ol>';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Admission Letter — {$e($application->application_number)}</title>
<style>
  body { font-family: Georgia, 'Times New Roman', serif; color: #111827; margin: 0; background: #f3f4f6; }
  .letter { max-width: 760px; margin: 32px auto; background: #fff; padding: 48px 56px; border-top: 10px solid {$primary}; }
  .school { color: {$secondary}; font-size: 28px; margin: 12px 0 4px; }
  .contact { color: #4b5563; font-size: 13px; font-family: Arial, sans-serif; }
  h1 { color: {$primary}; font-size: 22px; letter-spacing: .04em; text-transform: uppercase; }
  table { border-collapse: collapse; margin: 20px 0; font-family: Arial, sans-serif; font-size: 14px; }
  th { text-align: left; padding: 6px 24px 6px 0; color: #4b5563; font-weight: 600; }
  td { padding: 6px 0; }
  .body { white-space: pre-line; line-height: 1.7; }
  .print-hint { max-width: 760px; margin: 0 auto 32px; font-family: Arial, sans-serif; font-size: 13px; color: #4b5563; }
  @media print { body { background: #fff; } .letter { margin: 0; max-width: none; } .print-hint { display: none; } }
</style>
</head>
<body>
<div class="letter">
  {$logo}
  <div class="school">{$e($settings->school_name)}</div>
  <div class="contact">{$e($settings->address)} {$e($settings->contact_email)} {$e($settings->contact_phone)}</div>
  <h1>Admission Letter</h1>
  <p>{$e($date)}</p>
  <p>Dear {$e($application->applicant_name)},</p>
  <p class="body">{$e($body)}</p>
  <table>
    <tr><th>Student</th><td>{$e($application->child_name)}</td></tr>
    <tr><th>Application number</th><td>{$e($application->application_number)}</td></tr>
    <tr><th>Class offered</th><td>{$e($className)}</td></tr>
    <tr><th>Decision</th><td>Accepted</td></tr>
    {$extraRows}
  </table>
  {$nextSteps}
  <p>Yours faithfully,<br><strong>Admissions Office</strong><br>{$e($settings->school_name)}</p>
</div>
<p class="print-hint">To save this letter as a PDF, use your browser's Print function and choose “Save as PDF”.</p>
</body>
</html>
HTML;
    }

    // ------------------------------------------------------------------
    // Audit
    // ------------------------------------------------------------------

    public function audit(string $action, Application $application, ?int $actorId, array $newValues = [], ?Request $request = null): void
    {
        try {
            AuditLog::create([
                'user_id' => $actorId,
                'action' => $action,
                'model_type' => Application::class,
                'model_id' => $application->id,
                'new_values' => $newValues ?: null,
                'ip_address' => $request?->ip() ?? request()?->ip(),
                'user_agent' => $request?->userAgent() ?? request()?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Admissions audit log write failed', ['error' => $e->getMessage()]);
        }
    }
}

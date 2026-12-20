<?php

namespace App\Features\Admissions\Controllers;

use App\Features\Admissions\Services\AdmissionsException;
use App\Features\Admissions\Services\AdmissionsService;
use App\Features\Documents\Services\PrivateDocumentStorage;
use App\Features\Documents\Services\StorageQuota;
use App\Features\Notifications\Services\NotificationService;
use App\Features\Payments\Services\PaymentException;
use App\Features\Payments\Services\PaymentPresenter;
use App\Features\Payments\Services\PaymentService;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplicationController extends Controller
{
    public function __construct(private AdmissionsService $admissions) {}

    /**
     * Admin queue: search name/email/phone/child/number; filter
     * status, class_id, fee (paid|unpaid|not_required), schedule
     * (scheduled|unscheduled|exam|interview).
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $this->admissions->filteredQuery($request)
            ->with(['documents', 'desiredClass', 'feeInvoice', 'scheduleAssignments.slot'])
            ->latest()
            ->paginate($perPage);
        $paginator->getCollection()->transform(
            fn (Application $a) => $this->admissions->present($a, admin: true)
        );

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    /** CSV export of the filtered queue (admin only, formula-safe). */
    public function export(Request $request): StreamedResponse
    {
        // Chunked streaming: the queue can grow unboundedly, so the
        // export never loads every application (with relations)
        // into memory at once.
        $count = $this->admissions->filteredQuery($request)->count();
        $query = $this->admissions->filteredQuery($request)
            ->with(['desiredClass', 'feeInvoice', 'scheduleAssignments.slot'])
            ->latest();

        $this->admissions->audit('admissions.applications_exported', new Application, $request->user()?->id, [
            'count' => $count,
            'filters' => $request->only(['search', 'status', 'class_id', 'fee', 'schedule']),
        ], $request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            $row = fn (array $cells) => fputcsv($out, array_map(
                fn ($c) => AdmissionsService::csvCell($c),
                $cells,
            ));
            $row([
                'Application number', 'Child name', 'Applicant name', 'Applicant email',
                'Applicant phone', 'Desired class', 'Status', 'Fee status', 'Fee amount (NGN)',
                'Schedule', 'Submitted at',
            ]);
            foreach ($query->lazyById(200) as $application) {
                $fee = $this->admissions->feeStatus($application);
                $schedule = $application->scheduleAssignments
                    ->where('status', 'assigned')
                    ->map(fn ($a) => ($a->slot?->type ?? '') . ' ' . ($a->slot?->starts_at?->format('Y-m-d H:i') ?? '') . ' @ ' . ($a->slot?->venue ?? ''))
                    ->implode('; ');
                $row([
                    $application->application_number,
                    $application->child_name,
                    $application->applicant_name,
                    $application->applicant_email,
                    $application->applicant_phone,
                    $application->desiredClass
                        ? trim($application->desiredClass->name . ' ' . ($application->desiredClass->section ?? ''))
                        : ($application->desired_class_name ?? ''),
                    $application->status,
                    $fee['status'],
                    $fee['amount'] ?? '',
                    $schedule,
                    $application->submitted_at?->toIso8601String() ?? '',
                ]);
            }
            fclose($out);
        }, 'admissions-applications.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function show(int $id): JsonResponse
    {
        $application = Application::with(['documents', 'desiredClass', 'feeInvoice', 'scheduleAssignments.slot'])->find($id);
        if (!$application) {
            return $this->notFound();
        }

        $data = $this->admissions->present($application, admin: true);
        $data['communications'] = $application->communications()->latest()->get()
            ->map(fn ($c) => $this->presentCommunication($c))->all();

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Submit a new application (public). Returns the application
     * number and the tracking token (shown once; only its hash is
     * stored) plus the application-fee state. When a fee is
     * configured, its invoice is created here with the amount
     * snapshotted from settings — pay-after-submit is the next step.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'applicant_name' => 'required|string|max:255',
            'applicant_email' => 'required|email',
            'applicant_phone' => 'required|string|max:20',
            'child_name' => 'required|string|max:255',
            'child_dob' => $this->childDobRules(),
            'child_gender' => 'required|in:male,female',
            'desired_class_id' => 'nullable|integer|exists:classes,id',
            // Grade chosen by name when no class row is referenced;
            // address/current school/interest are stored and shown
            // in admin review — nothing the form collects is dropped.
            'desired_class_name' => 'nullable|string|in:' . implode(',', AdmissionsService::GRADE_OPTIONS),
            'applicant_address' => 'nullable|string|max:1000',
            'current_school' => 'nullable|string|max:255',
            'interested_subject' => 'nullable|string|max:100',
        ]);

        $trackingToken = $this->admissions->newTrackingToken();
        $validated['applicant_email'] = strtolower(trim($validated['applicant_email']));
        $validated['child_name'] = trim($validated['child_name']);

        $application = DB::transaction(function () use ($validated, $trackingToken) {
            // Duplicate guard: one active application per applicant
            // email + child name + date of birth. A prior rejected
            // (or withdrawn) application does not block re-applying.
            $duplicate = Application::whereRaw('LOWER(applicant_email) = ?', [$validated['applicant_email']])
                ->whereRaw('LOWER(TRIM(child_name)) = ?', [strtolower($validated['child_name'])])
                ->whereDate('child_dob', $validated['child_dob'])
                ->whereNotIn('status', ['rejected', 'withdrawn'])
                ->lockForUpdate()
                ->first();
            if ($duplicate) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'child_name' => [
                        'An application for this child already exists (application '
                        . $duplicate->application_number . ', status: '
                        . str_replace('_', ' ', $duplicate->status) . '). '
                        . 'Please track that application instead of submitting a new one, '
                        . 'or contact the school office if you need help.',
                    ],
                ]);
            }

            do {
                $applicationNumber = 'APP-' . strtoupper(Str::random(8));
            } while (Application::where('application_number', $applicationNumber)->exists());

            $application = Application::create([
                ...$validated,
                'application_number' => $applicationNumber,
                'tracking_token_hash' => $this->admissions->hashTrackingToken($trackingToken),
                'status' => 'pending',
                'submitted_at' => now(),
            ]);

            $this->admissions->ensureFeeInvoice($application);

            return $application;
        });

        // Confirmation email to the applicant (tracking-token link
        // only in that email) + staff in-app heads-up. Failure-safe:
        // the application is already stored.
        app(NotificationService::class)->applicationSubmitted($application, $trackingToken);

        $data = $this->admissions->present($application->fresh());
        $data['tracking_token'] = $trackingToken;

        return response()->json([
            'success' => true,
            'message' => 'Application submitted successfully.',
            'data' => $data,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'applicant_name' => 'sometimes|string|max:255',
            'applicant_email' => 'sometimes|email',
            'applicant_phone' => 'sometimes|string|max:20',
            'child_name' => 'sometimes|string|max:255',
            'child_dob' => $this->childDobRules(sometimes: true),
            'child_gender' => 'sometimes|in:male,female',
            'desired_class_id' => 'nullable|integer|exists:classes,id',
            'desired_class_name' => 'nullable|string|in:' . implode(',', AdmissionsService::GRADE_OPTIONS),
            'applicant_address' => 'nullable|string|max:1000',
            'current_school' => 'nullable|string|max:255',
            'interested_subject' => 'nullable|string|max:100',
        ]);

        if (isset($validated['applicant_email'])) {
            $validated['applicant_email'] = strtolower(trim($validated['applicant_email']));
        }

        $application->update($validated);
        $this->admissions->audit('admissions.application_updated', $application, $request->user()?->id, [
            'fields' => array_keys($validated),
        ], $request);

        return response()->json([
            'success' => true,
            'message' => 'Application updated.',
            'data' => $this->admissions->present($application->fresh(), admin: true),
        ]);
    }

    /**
     * Public class options for the apply form: real class rows when
     * the school has created them (submit desired_class_id), plus
     * the canonical grade ladder (submit desired_class_name) so
     * every grade — Primary 4-6, JSS 3, SSS 2-3 included — is
     * always selectable and stored.
     */
    public function classOptions(): JsonResponse
    {
        $classes = \App\Models\SchoolClass::query()
            ->orderBy('name')->orderBy('section')
            ->get(['id', 'name', 'section'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'section' => $c->section,
                'label' => trim($c->name . ' ' . ($c->section ?? '')),
            ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'classes' => $classes,
                'grades' => AdmissionsService::GRADE_OPTIONS,
            ],
        ]);
    }

    /**
     * Applicant document upload (tracking-credential authenticated,
     * NOT admin-only): the parent who applied can attach birth
     * certificate / report card etc. from the apply confirmation or
     * tracking page. Private disk, same restrictions as admin
     * uploads, quota-checked, visible in admin review.
     */
    public function uploadDocumentPublic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'application_number' => 'required|string',
            'applicant_email' => 'nullable|email',
            'tracking_token' => 'nullable|string|max:255',
            'document_type' => 'required|string|max:50',
            'file' => PrivateDocumentStorage::fileRules(),
        ]);

        $application = $this->trackingApplication($request, $validated);
        if (!$application) {
            return $this->notFound();
        }
        if (in_array($application->status, ['rejected', 'enrolled'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Documents can no longer be added to this application. Please contact the school office.',
            ], 422);
        }

        StorageQuota::assertCanStore(null, (int) $request->file('file')->getSize());

        StorageQuota::assertCanStore($request->user()?->id, (int) $request->file('file')->getSize());

        $stored = app(PrivateDocumentStorage::class)
            ->store($request->file('file'), 'documents/applications');

        $document = ApplicationDocument::create([
            'application_id' => $application->id,
            'document_type' => $validated['document_type'],
            'file_path' => $stored['file_path'],
            'file_name' => $stored['file_name'],
            'file_size' => $stored['file_size'],
            'mime_type' => $stored['mime_type'],
            'uploaded_by' => null,
            'uploaded_at' => now(),
            'verification_status' => 'pending',
        ]);

        app(NotificationService::class)->applicantDocumentUploaded($application, $document);

        $this->admissions->audit('admissions.applicant_document_uploaded', $application, null, [
            'document_id' => $document->id,
            'document_type' => $document->document_type,
        ], $request);

        return response()->json([
            'success' => true,
            'message' => 'Document uploaded.',
            'data' => $document,
        ], 201);
    }

    public function uploadDocument(Request $request, int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'document_type' => 'required|string|max:50',
            'file' => PrivateDocumentStorage::fileRules(),
        ]);

        // Children's documents go to the private disk under a random
        // stored name; they are served only through the authenticated
        // download endpoints in the Documents feature. file_path is
        // hidden on the model, so it never appears in this response.
        $stored = app(PrivateDocumentStorage::class)
            ->store($request->file('file'), 'documents/applications');

        $document = ApplicationDocument::create([
            'application_id' => $application->id,
            'document_type' => $validated['document_type'],
            'file_path' => $stored['file_path'],
            'file_name' => $stored['file_name'],
            'file_size' => $stored['file_size'],
            'mime_type' => $stored['mime_type'],
            'uploaded_by' => $request->user()?->id,
            'uploaded_at' => now(),
            'verification_status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Document uploaded.',
            'data' => $document,
        ], 201);
    }

    public function documents(int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $application->documents]);
    }

    /**
     * Update application status (admin only). Review-stage statuses
     * require a settled application fee; `enrolled` is reachable only
     * through conversion, and an enrolled application cannot be moved
     * back. Optional notify=true emails the applicant (template).
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', Application::ADMIN_SETTABLE_STATUSES),
            'decision_notes' => 'nullable|string',
            'notify' => 'sometimes|boolean',
        ]);

        if ($application->status === 'enrolled') {
            return response()->json([
                'success' => false,
                'message' => 'This application has been converted to enrollment and its status can no longer be changed.',
            ], 422);
        }

        if (in_array($validated['status'], AdmissionsService::FEE_GATED_STATUSES, true)
            && !$this->admissions->feeSettled($application)) {
            $fee = $this->admissions->feeStatus($application);

            return response()->json([
                'success' => false,
                'message' => 'The application fee (NGN ' . $fee['balance'] . ' outstanding) must be paid before this application can move to '
                    . str_replace('_', ' ', $validated['status']) . '.',
            ], 422);
        }

        $old = $application->status;
        $isDecision = in_array($validated['status'], ['approved', 'rejected', 'waitlisted'], true);
        $application->update([
            'status' => $validated['status'],
            'decision' => $isDecision ? $validated['status'] : $application->decision,
            // Stamp the decision date the admission letter is dated
            // with; re-deciding re-stamps it.
            'decided_at' => $isDecision ? now() : $application->decided_at,
            'decision_notes' => $validated['decision_notes'] ?? $application->decision_notes,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        $this->admissions->audit('admissions.status_updated', $application, $request->user()->id, [
            'from' => $old,
            'to' => $validated['status'],
        ], $request);

        $emailedTemplate = false;
        if ($request->boolean('notify')) {
            $template = in_array($validated['status'], ['approved', 'rejected', 'waitlisted'], true)
                ? 'decision' : 'status_change';
            $message = $this->admissions->templateMessage($application->fresh(), $template);
            $this->admissions->communicate($application, $request->user(), $message['subject'], $message['body'], $template);
            $emailedTemplate = true;
        }

        // In-app + email notification on an actual status change
        // (preference-respecting for account holders; direct email
        // for applicants without an account). The template email
        // above suppresses the duplicate email copy.
        if ($old !== $validated['status']) {
            app(NotificationService::class)->admissionsStatusChanged(
                $application->fresh(),
                $old,
                $validated['status'],
                alreadyEmailed: $emailedTemplate,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Status updated.',
            'data' => $this->admissions->present($application->fresh(), admin: true),
        ]);
    }

    /**
     * Track an application (public): application number + tracking
     * token and/or applicant email. Shows fee state, schedule and
     * whether the admission letter is available.
     */
    public function track(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'application_number' => 'required|string',
            'applicant_email' => 'nullable|email',
            'tracking_token' => 'nullable|string|max:255',
        ]);

        $application = $this->trackingApplication($request, $validated);
        if (!$application) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => $this->admissions->present($application),
        ]);
    }

    /**
     * Start the application-fee checkout (public, tracking-credential
     * authenticated). The amount is server-derived from the fee
     * invoice; any client-supplied amount is ignored.
     */
    public function payFee(Request $request, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'application_number' => 'required|string',
            'applicant_email' => 'nullable|email',
            'tracking_token' => 'nullable|string|max:255',
            'gateway' => 'required|in:paystack,flutterwave',
        ]);

        $application = $this->trackingApplication($request, $validated);
        if (!$application) {
            return $this->notFound();
        }

        $idempotencyKey = $request->header('Idempotency-Key');
        if ($idempotencyKey !== null && strlen($idempotencyKey) > 255) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key is too long.',
            ], 422);
        }

        try {
            $result = $payments->initializeForApplication($application, $validated['gateway'], $idempotencyKey);
        } catch (PaymentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'payment' => PaymentPresenter::payment($result['payment']),
                'reference' => $result['payment']->gateway_reference,
                'authorization_url' => $result['authorization_url'],
                'fee' => $this->admissions->feeStatus($application->fresh()),
            ],
        ]);
    }

    /** Verify an application-fee payment (tracking-credential auth). */
    public function verifyFee(Request $request, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'application_number' => 'required|string',
            'applicant_email' => 'nullable|email',
            'tracking_token' => 'nullable|string|max:255',
            'gateway' => 'required|in:paystack,flutterwave',
            'reference' => 'required|string|max:255',
        ]);

        $application = $this->trackingApplication($request, $validated);
        if (!$application) {
            return $this->notFound();
        }

        try {
            $result = $payments->verifyForApplication($application, $validated['gateway'], $validated['reference']);
        } catch (PaymentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        }

        $data = [
            'payment' => PaymentPresenter::payment($result['payment']),
            'fee' => $this->admissions->feeStatus($application->fresh()),
            'receipt' => $result['receipt'] ? PaymentPresenter::receipt($result['receipt']) : null,
        ];

        if ($result['mismatch']) {
            return response()->json([
                'success' => false,
                'message' => 'Gateway amount or currency does not match this payment. It has been flagged for review and not credited.',
                'data' => $data,
            ], 422);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** Admission letter for the applicant (tracking-credential auth). */
    public function letterPublic(Request $request)
    {
        $validated = $request->validate([
            'application_number' => 'required|string',
            'applicant_email' => 'nullable|email',
            'tracking_token' => 'nullable|string|max:255',
        ]);

        $application = $this->trackingApplication($request, $validated);
        if (!$application) {
            return $this->notFound();
        }

        return $this->letterResponse($application, null, $request);
    }

    /** Admission letter for admins. */
    public function letterAdmin(Request $request, int $id)
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        return $this->letterResponse($application, $request->user()?->id, $request);
    }

    private function letterResponse(Application $application, ?int $actorId, Request $request)
    {
        if (!$application->isAccepted()) {
            return response()->json([
                'success' => false,
                'message' => 'An admission letter is available only for accepted applicants.',
            ], 403);
        }

        $this->admissions->audit('admissions.letter_downloaded', $application, $actorId, [
            'via' => $actorId ? 'admin' : 'tracking',
        ], $request);

        return response($this->admissions->letterHtml($application), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="admission-letter-'
                . $application->application_number . '.html"',
        ]);
    }

    /**
     * Convert an approved application to a student + parent account
     * (admin only, idempotent). Optional class_id overrides the
     * desired class; resend_setup re-sends the account-setup emails.
     */
    public function convert(Request $request, int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'class_id' => 'nullable|integer|exists:classes,id',
            'resend_setup' => 'sometimes|boolean',
            // Optional student login to provision/link at conversion;
            // sets students.user_id (see AdmissionsService::convert).
            'student_email' => 'nullable|email|max:255',
        ]);

        try {
            $result = $this->admissions->convert(
                $application,
                $request->user(),
                isset($validated['class_id']) ? (int) $validated['class_id'] : null,
                $request->boolean('resend_setup'),
                $validated['student_email'] ?? null,
            );
        } catch (AdmissionsException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        }

        $student = $result['student'];

        return response()->json([
            'success' => true,
            'message' => $result['already_enrolled']
                ? 'This application was already converted; returning the existing enrollment.'
                : 'Application converted to enrollment.',
            'data' => [
                'application' => $this->admissions->present($result['application'], admin: true),
                'student' => [
                    'id' => $student->id,
                    'admission_number' => $student->admission_number,
                    'first_name' => $student->first_name,
                    'last_name' => $student->last_name,
                    'class_id' => $student->class_id,
                    'parent_id' => $student->parent_id,
                    'status' => $student->status,
                ],
                'parent_user' => $result['user'] ? [
                    'id' => $result['user']->id,
                    'name' => $result['user']->name,
                    'email' => $result['user']->email,
                    'role' => $result['user']->role,
                    'email_verified' => (bool) $result['user']->email_verified_at,
                ] : null,
                'student_user' => ($result['student_user'] ?? null) ? [
                    'id' => $result['student_user']->id,
                    'email' => $result['student_user']->email,
                    'role' => $result['student_user']->role,
                ] : null,
                'already_enrolled' => $result['already_enrolled'],
                'setup_email_sent' => $result['setup_email_sent'],
            ],
        ]);
    }

    /** Message the applicant: queued mail + recorded communication. */
    public function message(Request $request, int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'template' => 'nullable|in:custom,status_change,decision,schedule',
            'subject' => 'nullable|string|max:255',
            'body' => 'nullable|string|max:10000',
        ]);

        $template = $validated['template'] ?? 'custom';
        if ($template !== 'custom') {
            $defaults = $this->admissions->templateMessage($application, $template);
            $subject = trim((string) ($validated['subject'] ?? '')) ?: $defaults['subject'];
            $body = trim((string) ($validated['body'] ?? '')) ?: $defaults['body'];
        } else {
            $subject = trim((string) ($validated['subject'] ?? ''));
            $body = trim((string) ($validated['body'] ?? ''));
            if ($subject === '' || $body === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'A subject and message body are required.',
                ], 422);
            }
        }

        $log = $this->admissions->communicate($application, $request->user(), $subject, $body, $template);
        $this->admissions->audit('admissions.applicant_messaged', $application, $request->user()->id, [
            'communication_id' => $log->id,
            'template' => $template,
            'status' => $log->status,
        ], $request);

        return response()->json([
            'success' => $log->status === 'queued',
            'message' => $log->status === 'queued'
                ? 'Message queued to the applicant.'
                : 'The message was recorded but could not be queued for sending.',
            'data' => $this->presentCommunication($log),
        ], $log->status === 'queued' ? 201 : 502);
    }

    public function communications(int $id): JsonResponse
    {
        $application = Application::find($id);
        if (!$application) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => $application->communications()->latest()->get()
                ->map(fn ($c) => $this->presentCommunication($c))->all(),
        ]);
    }

    private function presentCommunication($communication): array
    {
        return [
            'id' => $communication->id,
            'application_id' => $communication->application_id,
            'sent_by' => $communication->sent_by,
            'channel' => $communication->channel,
            'recipient_email' => $communication->recipient_email,
            'subject' => $communication->subject,
            'body' => $communication->body,
            'template' => $communication->template,
            'status' => $communication->status,
            'created_at' => $communication->created_at?->toIso8601String(),
        ];
    }

    private function trackingApplication(Request $request, array $validated): ?Application
    {
        // Application number alone is never enough (422, matching the
        // pre-existing tracking contract); a wrong credential is 404.
        if (empty($validated['applicant_email']) && empty($validated['tracking_token'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'applicant_email' => ['Provide your applicant email or tracking token as well as the application number.'],
            ]);
        }

        return $this->admissions->authenticateTracking(
            $validated['application_number'] ?? null,
            $validated['applicant_email'] ?? null,
            $validated['tracking_token'] ?? null,
        );
    }

    /**
     * child_dob sanity: a real past date, age 2..25 at submission
     * (nursery through late secondary / mature applicants).
     */
    private function childDobRules(bool $sometimes = false): array
    {
        return [
            $sometimes ? 'sometimes' : 'required',
            'date',
            'before:today',
            'before_or_equal:' . now()->subYears(2)->toDateString(),
            'after:' . now()->subYears(26)->toDateString(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Application not found.',
        ], 404);
    }
}

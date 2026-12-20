<?php

namespace App\Features\Notifications\Services;

use App\Mail\NotificationMail;
use App\Models\Announcement;
use App\Models\Assignment;
use App\Models\Submission;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\ApplicationScheduleAssignment;
use App\Models\Attendance;
use App\Models\ContactMessage;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\SchoolClass;
use App\Models\SchoolTour;
use App\Models\Teacher;
use App\Models\Message;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Single delivery path for user notifications: in-app record + queued
 * mail, honouring the recipient's per-category preferences, deduped on
 * (user_id, dedupe_key) so a repeated event (gateway webhook replay,
 * queue retry, double publish, status re-save) notifies exactly once.
 *
 * The dedupe row is recorded even when in-app is switched off
 * (in_app_visible = false hides it from the list) and even when both
 * channels are off, so turning a preference back on later never
 * replays an old event. Email is queued only when the row is newly
 * created. Callers must invoke this outside any money transaction:
 * a unique-violation inside a Postgres transaction would abort it.
 */
class NotificationService
{
    /**
     * @param  array<string, mixed>  $data
     * @param  bool|null  $emailOverride  false suppresses the email copy
     *                                    (e.g. the caller already emailed
     *                                    the applicant a template message)
     */
    public function notify(
        User $user,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $actionUrl = null,
        ?string $dedupeKey = null,
        array $data = [],
        ?bool $emailOverride = null,
    ): ?Notification {
        $prefs = NotificationPreference::effectiveFor($user->id, $category);
        $sendEmail = $emailOverride ?? $prefs['email'];

        $attributes = [
            'user_id' => $user->id,
            'type' => $type,
            'category' => $category,
            'title' => $title,
            'body' => $body,
            'data' => $data !== [] ? $data : null,
            'action_url' => $actionUrl,
            'dedupe_key' => $dedupeKey,
            'in_app_visible' => $prefs['in_app'],
        ];

        if ($dedupeKey === null) {
            $notification = Notification::create($attributes);
            $isNew = true;
        } else {
            try {
                $notification = Notification::firstOrCreate(
                    ['user_id' => $user->id, 'dedupe_key' => $dedupeKey],
                    $attributes,
                );
                $isNew = $notification->wasRecentlyCreated;
            } catch (QueryException) {
                // Concurrent delivery won the unique index: this event
                // has already been notified (and emailed) by the winner.
                return Notification::query()
                    ->where('user_id', $user->id)
                    ->where('dedupe_key', $dedupeKey)
                    ->first();
            }
        }

        if ($isNew && $sendEmail && $user->email) {
            Mail::to($user->email)->queue(new NotificationMail(
                $title,
                $body,
                $this->schoolName(),
                $actionUrl,
            ));
        }

        return $notification;
    }

    /**
     * Payment receipt after a payment becomes successful. Payers with
     * an account get the preference-respecting in-app + email copy;
     * application-fee payers have no account yet, so (only on the
     * newly-successful transition, $allowGuestEmail) the receipt is
     * emailed to the applicant address. Dedupe key makes webhook /
     * verify / reconciliation replays notify once.
     */
    public function paymentReceipt(Payment $payment, bool $allowGuestEmail = false): void
    {
        $this->safely(fn () => $this->paymentReceiptInner($payment, $allowGuestEmail));
    }

    private function paymentReceiptInner(Payment $payment, bool $allowGuestEmail = false): void
    {
        $receipt = $payment->receipt()->first();
        $amount = 'NGN ' . number_format((float) $payment->amount, 2);
        $title = 'Payment received — ' . $amount;
        $body = 'We have received your payment of ' . $amount . '.'
            . ($receipt ? ' Receipt number: ' . $receipt->receipt_number . '.' : '')
            . ' Thank you.';

        if ($payment->user_id) {
            $user = User::find($payment->user_id);
            if ($user) {
                $this->notify(
                    $user,
                    'payments',
                    'payment_receipt',
                    $title,
                    $body,
                    '/parent/payments',
                    'payment:' . $payment->id . ':receipt',
                    ['payment_id' => $payment->id, 'receipt_number' => $receipt?->receipt_number],
                );
            }

            return;
        }

        if ($allowGuestEmail) {
            $application = $payment->invoice?->application_id
                ? Application::find($payment->invoice->application_id)
                : null;
            if ($application?->applicant_email) {
                Mail::to($application->applicant_email)->queue(new NotificationMail(
                    $title,
                    $body,
                    $this->schoolName(),
                    '/admissions/track',
                ));
            }
        }
    }

    /**
     * Admissions status change. The applicant usually has no account
     * yet: a matching user (by email) gets the preference-respecting
     * copy; otherwise the applicant is emailed directly unless the
     * caller already sent the template email ($alreadyEmailed), in
     * which case only the in-app record is created for account holders.
     */
    public function admissionsStatusChanged(
        Application $application,
        string $from,
        string $to,
        bool $alreadyEmailed = false,
    ): void {
        $this->safely(fn () => $this->admissionsStatusChangedInner($application, $from, $to, $alreadyEmailed));
    }

    private function admissionsStatusChangedInner(
        Application $application,
        string $from,
        string $to,
        bool $alreadyEmailed = false,
    ): void {
        if ($from === $to) {
            return;
        }

        $label = str_replace('_', ' ', $to);
        $title = 'Application update: ' . $label;
        $body = 'The status of application ' . $application->application_number
            . ' for ' . $application->child_name . ' is now "' . $label . '".';

        $user = $application->applicant_email
            ? User::where('email', strtolower(trim($application->applicant_email)))->first()
            : null;

        if ($user) {
            $this->notify(
                $user,
                'admissions',
                'admissions_status',
                $title,
                $body,
                '/admissions/track',
                'admissions:' . $application->id . ':' . $from . '>' . $to
                    . ':' . ($application->reviewed_at?->toIso8601String() ?? ''),
                ['application_id' => $application->id, 'from' => $from, 'to' => $to],
                emailOverride: $alreadyEmailed ? false : null,
            );

            return;
        }

        if (!$alreadyEmailed && $application->applicant_email) {
            Mail::to($application->applicant_email)->queue(new NotificationMail(
                $title,
                $body,
                $this->schoolName(),
                '/admissions/track',
            ));
        }
    }

    /**
     * Announcement published: notify the audience (parents / teachers /
     * students for 'all'; parents + students + class teacher for a class). Runs from a queued job so a large audience
     * never blocks the admin request, and so scheduled announcements
     * notify at their publish time. Re-checks publish state at run
     * time; dedupe makes retries and re-publishes notify once.
     */
    public function announcementPublished(Announcement $announcement): void
    {
        if (!$announcement->is_published
            || ($announcement->published_at && $announcement->published_at->isFuture())
            || ($announcement->expires_at && $announcement->expires_at->isPast())) {
            return;
        }

        foreach ($this->announcementRecipients($announcement) as $user) {
            $this->notify(
                $user,
                'announcements',
                'announcement',
                $announcement->title,
                $announcement->content,
                match ($user->role) { 'teacher' => '/teacher', 'student' => '/student/announcements', default => '/parent/announcements' },
                'announcement:' . $announcement->id,
                ['announcement_id' => $announcement->id],
            );
        }
    }

    /** @return iterable<User> */
    private function announcementRecipients(Announcement $announcement): iterable
    {
        $query = User::query()->where(
            fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'disabled')
        );

        switch ($announcement->audience) {
            case 'parents':
                $query->where('role', 'parent');
                break;
            case 'teachers':
                $query->where('role', 'teacher');
                break;
            case 'class':
                $students = Student::query()
                    ->where('class_id', $announcement->class_id)
                    ->where('status', 'active')
                    ->get(['id', 'user_id', 'parent_id']);
                $userIds = ParentModel::query()
                    ->whereIn('id', $students->pluck('parent_id')->filter()->unique())
                    ->pluck('user_id')
                    ->merge($students->pluck('user_id')->filter());
                // The class (form) teacher hears about class notices too.
                $teacherId = SchoolClass::whereKey($announcement->class_id)->value('teacher_id');
                if ($teacherId) {
                    $teacherUserId = Teacher::whereKey($teacherId)->value('user_id');
                    if ($teacherUserId) {
                        $userIds->push($teacherUserId);
                    }
                }
                $query->whereIn('id', $userIds->unique()->values());
                break;
            default: // all: parents, teachers and students with logins
                $query->whereIn('role', ['parent', 'teacher', 'student']);
        }

        // The publisher never notifies themselves.
        if ($announcement->published_by) {
            $query->where('id', '!=', $announcement->published_by);
        }

        return $query->orderBy('id')->cursor();
    }

    /** New portal message for its recipient (subject only, no body). */
    public function messageReceived(Message $message): void
    {
        $this->safely(fn () => $this->messageReceivedInner($message));
    }

    private function messageReceivedInner(Message $message): void
    {
        $recipient = User::find($message->recipient_id);
        if (!$recipient || $recipient->id === $message->sender_id) {
            return;
        }

        $senderName = User::whereKey($message->sender_id)->value('name') ?? 'the school';
        $isAdmin = in_array($recipient->role, ['super_admin', 'school_admin'], true);

        $this->notify(
            $recipient,
            'messages',
            'message',
            'New message: ' . $message->subject,
            'You have a new message from ' . $senderName . ' about "'
                . $message->subject . '". Open your messages to read and reply.',
            $isAdmin ? '/admin/messages' : '/parent/messages',
            // Suppression window: a burst of replies in one thread
            // notifies (and emails) once per 15 minutes, not once
            // per message. The dedupe row is the suppression record.
            'message:thread:' . ($message->thread_id ?? $message->id)
                . ':' . intdiv(now()->timestamp, 900),
            ['message_id' => $message->id, 'thread_id' => $message->thread_id],
        );
    }

    /**
     * New public contact-form enquiry: in-app notification (category
     * messages, no email copy) for every enabled full admin and
     * admissions officer — the roles that can open the enquiry inbox.
     * Deduped per enquiry, so a retried submit path notifies once.
     * The enquiry body itself is not copied into the notification.
     */
    public function contactEnquiryReceived(ContactMessage $enquiry): void
    {
        $this->safely(function () use ($enquiry) {
            $recipients = User::query()
                ->whereIn('role', ['super_admin', 'school_admin', 'admissions_officer'])
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'disabled'))
                ->orderBy('id')
                ->get();

            $subject = trim((string) $enquiry->subject);
            $title = 'New website enquiry' . ($subject !== '' ? ': ' . $subject : '');
            $body = $enquiry->name . ' (' . $enquiry->email . ') sent an enquiry '
                . 'via the website contact form. Open Enquiries to read and reply.';

            foreach ($recipients as $user) {
                $this->notify(
                    $user,
                    'messages',
                    'contact_enquiry',
                    $title,
                    $body,
                    '/admin/enquiries',
                    'contact-enquiry:' . $enquiry->id,
                    ['contact_message_id' => $enquiry->id],
                    emailOverride: false,
                );
            }
        });
    }

    /**
     * Assignment published: notify active students in the class who
     * have a login, plus their parents. Dedupe key makes a repeat
     * publish (or a publish-after-edit) notify exactly once.
     */
    public function assignmentPublished(Assignment $assignment): void
    {
        $this->safely(fn () => $this->assignmentPublishedInner($assignment));
    }

    private function assignmentPublishedInner(Assignment $assignment): void
    {
        $students = Student::query()
            ->where('class_id', $assignment->class_id)
            ->where('status', 'active')
            ->get(['id', 'user_id', 'parent_id']);

        $title = 'New assignment: ' . $assignment->title;
        $due = $assignment->due_at?->format('d M Y, H:i');
        $body = 'A new assignment "' . $assignment->title . '" has been published'
            . ($due ? ' and is due ' . $due : '') . '.';

        foreach ($this->usersByIds($students->pluck('user_id')) as $user) {
            $this->notify(
                $user,
                'assignments',
                'assignment_published',
                $title,
                $body,
                '/student/assignments',
                'assignment:' . $assignment->id . ':published',
                ['assignment_id' => $assignment->id],
            );
        }

        $parentUserIds = ParentModel::query()
            ->whereIn('id', $students->pluck('parent_id')->filter()->unique())
            ->pluck('user_id');
        foreach ($this->usersByIds($parentUserIds) as $user) {
            $this->notify(
                $user,
                'assignments',
                'assignment_published',
                $title,
                $body,
                '/parent/assignments',
                'assignment:' . $assignment->id . ':published',
                ['assignment_id' => $assignment->id],
            );
        }
    }

    /**
     * Submission graded: notify the student (if they have a login)
     * and their parent. The dedupe key carries the grading moment,
     * score and feedback, so a re-grade renotifies while a duplicate
     * delivery of the same grading does not.
     */
    public function submissionGraded(Submission $submission): void
    {
        $this->safely(fn () => $this->submissionGradedInner($submission));
    }

    private function submissionGradedInner(Submission $submission): void
    {
        $assignment = $submission->assignment()->first();
        $student = $submission->student()->first();
        if (!$assignment || !$student) {
            return;
        }

        $score = rtrim(rtrim(number_format((float) $submission->score, 2, '.', ''), '0'), '.');
        $max = rtrim(rtrim(number_format((float) $assignment->max_score, 2, '.', ''), '0'), '.');
        $title = 'Assignment graded: ' . $assignment->title;
        $body = '"' . $assignment->title . '" has been graded: '
            . $score . ' / ' . $max . '.'
            . ($submission->feedback ? ' Feedback: ' . $submission->feedback : '');
        $dedupeKey = 'submission:' . $submission->id . ':graded:'
            . ($submission->graded_at?->timestamp ?? 0)
            . ':' . $score . ':' . md5((string) $submission->feedback);

        foreach ($this->usersByIds(collect([$student->user_id])) as $user) {
            $this->notify(
                $user,
                'assignments',
                'submission_graded',
                $title,
                $body,
                '/student/assignments',
                $dedupeKey,
                ['assignment_id' => $assignment->id, 'submission_id' => $submission->id],
            );
        }

        $parentUserId = $student->parent_id
            ? ParentModel::whereKey($student->parent_id)->value('user_id')
            : null;
        foreach ($this->usersByIds(collect([$parentUserId])) as $user) {
            $this->notify(
                $user,
                'assignments',
                'submission_graded',
                $title,
                $body,
                '/parent/assignments',
                $dedupeKey,
                ['assignment_id' => $assignment->id, 'submission_id' => $submission->id],
            );
        }
    }

    // ------------------------------------------------------------------
    // Wave 2: tours / applications / enquiries / schedule / results /
    // attendance / invoices / documents. Every method is failure-safe
    // (safely()) and deduped; guest email goes through the queued
    // NotificationMail. Tracking tokens appear ONLY in the applicant's
    // own confirmation email link — never in staff notifications.
    // ------------------------------------------------------------------

    /** Enabled staff users for the given roles. @return iterable<User> */
    private function staffByRoles(array $roles): iterable
    {
        return User::query()
            ->whereIn('role', $roles)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'disabled'))
            ->orderBy('id')
            ->get();
    }

    private function guestEmail(?string $email, string $title, string $body, ?string $actionPath = null): void
    {
        if (!$email) {
            return;
        }
        Mail::to(strtolower(trim($email)))->queue(new NotificationMail(
            $title,
            $body,
            $this->schoolName(),
            $actionPath,
        ));
    }

    /** Parent user (+ optional student user) for a student record. */
    private function familyUsers(Student $student, bool $includeStudent = false): iterable
    {
        $ids = collect();
        if ($student->parent_id) {
            $ids->push(ParentModel::whereKey($student->parent_id)->value('user_id'));
        }
        if ($includeStudent) {
            $ids->push($student->user_id);
        }

        return $this->usersByIds($ids);
    }

    /** Tour booked (public): confirmation email to the booker + staff in-app. */
    public function tourBooked(SchoolTour $tour): void
    {
        $this->safely(function () use ($tour) {
            $when = $tour->preferred_date?->format('l, j F Y')
                . ($tour->preferred_time ? ' at ' . $tour->preferred_time : '');
            $this->guestEmail(
                $tour->email,
                'School tour booked — ' . $this->schoolName(),
                'Dear ' . $tour->parent_name . ",\n\nThank you for booking a school tour at "
                    . $this->schoolName() . ' for ' . $when . '. Your booking is currently '
                    . '"pending" — we will email you again once it is confirmed. '
                    . 'If you need to change anything, please contact the school office.',
            );

            foreach ($this->staffByRoles(['super_admin', 'school_admin', 'admissions_officer']) as $user) {
                $this->notify(
                    $user,
                    'admissions',
                    'tour_booked',
                    'New school tour booking',
                    $tour->parent_name . ' (' . $tour->email . ') booked a tour for ' . $when
                        . '. Open Admissions tours to confirm or reschedule it.',
                    '/admin/admissions/tours',
                    'tour:' . $tour->id . ':booked',
                    ['tour_id' => $tour->id],
                    emailOverride: false,
                );
            }
        });
    }

    /** Tour confirmed / cancelled / rescheduled / completed: email the booker. */
    public function tourUpdated(SchoolTour $tour, string $change): void
    {
        $this->safely(function () use ($tour, $change) {
            $when = $tour->preferred_date?->format('l, j F Y')
                . ($tour->preferred_time ? ' at ' . $tour->preferred_time : '');
            [$title, $body] = match ($change) {
                'confirmed' => [
                    'School tour confirmed — ' . $this->schoolName(),
                    'Dear ' . $tour->parent_name . ",\n\nYour school tour at " . $this->schoolName()
                        . ' is confirmed for ' . $when . '. We look forward to seeing you.',
                ],
                'cancelled' => [
                    'School tour cancelled — ' . $this->schoolName(),
                    'Dear ' . $tour->parent_name . ",\n\nYour school tour at " . $this->schoolName()
                        . ' scheduled for ' . $when . ' has been cancelled. '
                        . 'Please contact the school office if you would like to book another time.',
                ],
                'rescheduled' => [
                    'School tour rescheduled — ' . $this->schoolName(),
                    'Dear ' . $tour->parent_name . ",\n\nYour school tour at " . $this->schoolName()
                        . ' has been rescheduled to ' . $when . ' (status: ' . $tour->status . '). '
                        . 'Please contact the school office if that time does not work for you.',
                ],
                default => [
                    'School tour update — ' . $this->schoolName(),
                    'Dear ' . $tour->parent_name . ",\n\nYour school tour at " . $this->schoolName()
                        . ' for ' . $when . ' is now "' . $tour->status . '".',
                ],
            };
            $this->guestEmail($tour->email, $title, $body);
        });
    }

    /**
     * Application submitted: confirmation email to the applicant (the
     * ONLY place the plain tracking token is emailed, inside the
     * tracking link) + in-app heads-up for admissions staff.
     */
    public function applicationSubmitted(Application $application, string $trackingToken): void
    {
        $this->safely(function () use ($application, $trackingToken) {
            $trackPath = '/admissions/track?application_number='
                . urlencode((string) $application->application_number)
                . '&tracking_token=' . urlencode($trackingToken);
            $this->guestEmail(
                $application->applicant_email,
                'Application received — ' . $application->application_number . ' — ' . $this->schoolName(),
                'Dear ' . $application->applicant_name . ",\n\nThank you for applying to "
                    . $this->schoolName() . ' for ' . $application->child_name . '. '
                    . 'Your application number is ' . $application->application_number . ".\n\n"
                    . 'Use the link below to track the application, upload documents and pay any '
                    . 'application fee. Keep it private — anyone with the link can view the application status.',
                $trackPath,
            );

            foreach ($this->staffByRoles(['super_admin', 'school_admin', 'admissions_officer']) as $user) {
                $this->notify(
                    $user,
                    'admissions',
                    'application_submitted',
                    'New application: ' . $application->child_name,
                    'Application ' . $application->application_number . ' for '
                        . $application->child_name . ' was submitted by '
                        . $application->applicant_name . ' (' . $application->applicant_email . ').',
                    '/admin/admissions',
                    'application:' . $application->id . ':submitted',
                    ['application_id' => $application->id],
                    emailOverride: false,
                );
            }
        });
    }

    /** Applicant uploaded a document via tracking credentials: staff in-app. */
    public function applicantDocumentUploaded(Application $application, ApplicationDocument $document): void
    {
        $this->safely(function () use ($application, $document) {
            foreach ($this->staffByRoles(['super_admin', 'school_admin', 'admissions_officer']) as $user) {
                $this->notify(
                    $user,
                    'admissions',
                    'applicant_document_uploaded',
                    'Applicant document uploaded',
                    'A "' . $document->document_type . '" document was uploaded for application '
                        . $application->application_number . ' (' . $application->child_name . ').',
                    '/admin/admissions',
                    'application-document:' . $document->id . ':uploaded',
                    ['application_id' => $application->id, 'document_id' => $document->id],
                    emailOverride: false,
                );
            }
        });
    }

    /** Acknowledgement email to a public enquirer (queued, failure-safe). */
    public function enquiryAcknowledgement(ContactMessage $enquiry): void
    {
        $this->safely(function () use ($enquiry) {
            $subject = trim((string) $enquiry->subject);
            $this->guestEmail(
                $enquiry->email,
                'We received your enquiry — ' . $this->schoolName(),
                'Dear ' . $enquiry->name . ",\n\nThank you for contacting " . $this->schoolName()
                    . ($subject !== '' ? ' about "' . $subject . '"' : '')
                    . '. We have received your message and will get back to you soon.',
            );
        });
    }

    /** Exam/interview assignment cancelled or marked no-show: tell the applicant. */
    public function scheduleAssignmentChanged(ApplicationScheduleAssignment $assignment): void
    {
        if (!in_array($assignment->status, ['cancelled', 'no_show'], true)) {
            return;
        }
        $this->safely(function () use ($assignment) {
            $application = $assignment->application()->first();
            $slot = $assignment->slot()->first();
            if (!$application) {
                return;
            }
            $label = $assignment->status === 'cancelled' ? 'cancelled' : 'marked as no-show';
            $when = $slot?->starts_at?->format('l, j F Y \a\t g:i A');
            $title = 'Assessment schedule ' . $label . ' — ' . $this->schoolName();
            $body = 'Dear ' . $application->applicant_name . ",\n\nThe "
                . ($slot?->type ?? 'assessment') . ' appointment for ' . $application->child_name
                . ' (application ' . $application->application_number . ')'
                . ($when ? ' scheduled for ' . $when : '') . ' has been ' . $label . '. '
                . 'Please contact the school office to arrange a new time.';

            $user = $application->applicant_email
                ? User::where('email', strtolower(trim($application->applicant_email)))->first()
                : null;
            if ($user) {
                $this->notify(
                    $user,
                    'admissions',
                    'schedule_' . $assignment->status,
                    $title,
                    $body,
                    '/admissions/track',
                    'schedule-assignment:' . $assignment->id . ':' . $assignment->status
                        . ':' . ($assignment->updated_at?->timestamp ?? 0),
                    ['application_id' => $application->id, 'assignment_id' => $assignment->id],
                );
            } else {
                $this->guestEmail($application->applicant_email, $title, $body, '/admissions/track');
            }
        });
    }

    /**
     * Results published: notify each affected student's parent (and the
     * student login when present), once per publish batch.
     *
     * @param  iterable<int>  $studentIds
     */
    public function resultsPublished(iterable $studentIds, ?int $termId, int $batchTimestamp): void
    {
        $this->safely(function () use ($studentIds, $termId, $batchTimestamp) {
            $students = Student::query()->whereIn('id', collect($studentIds)->unique()->values())->get();
            foreach ($students as $student) {
                $name = trim($student->first_name . ' ' . $student->last_name);
                foreach ($this->familyUsers($student, includeStudent: true) as $user) {
                    $this->notify(
                        $user,
                        'results',
                        'results_published',
                        'Results published for ' . $name,
                        'New results for ' . $name . ' have been published. '
                            . 'Open the portal to view the report card.',
                        $user->role === 'student' ? '/student/results' : '/parent/results',
                        'results:' . $student->id . ':' . ($termId ?? 0) . ':' . $batchTimestamp,
                        ['student_id' => $student->id, 'term_id' => $termId],
                    );
                }
            }
        });
    }

    /** Student marked absent: notify the parent, deduped per student per day. */
    public function attendanceAbsent(Attendance $attendance): void
    {
        if ($attendance->status !== 'absent') {
            return;
        }
        $this->safely(function () use ($attendance) {
            $student = $attendance->student()->first();
            if (!$student) {
                return;
            }
            $name = trim($student->first_name . ' ' . $student->last_name);
            $date = $attendance->date?->toDateString() ?? now()->toDateString();
            foreach ($this->familyUsers($student) as $user) {
                $this->notify(
                    $user,
                    'attendance',
                    'attendance_absent',
                    $name . ' marked absent',
                    $name . ' was marked absent on ' . $date
                        . '. Please contact the school office if this is unexpected.',
                    '/parent/attendance',
                    'attendance:' . $student->id . ':' . $date . ':absent',
                    ['student_id' => $student->id, 'date' => $date],
                );
            }
        });
    }

    /** School-fee invoice issued: notify the student's parent. */
    public function invoiceIssued(Invoice $invoice): void
    {
        if (!$invoice->student_id || ($invoice->kind ?? null) === 'application_fee') {
            return;
        }
        $this->safely(function () use ($invoice) {
            $student = $invoice->student()->first();
            if (!$student) {
                return;
            }
            $name = trim($student->first_name . ' ' . $student->last_name);
            $amount = 'NGN ' . number_format((float) $invoice->amount, 2);
            foreach ($this->familyUsers($student) as $user) {
                $this->notify(
                    $user,
                    'payments',
                    'invoice_issued',
                    'New invoice for ' . $name . ' — ' . $amount,
                    'An invoice of ' . $amount . ' has been issued for ' . $name
                        . ($invoice->description ? ' (' . $invoice->description . ')' : '')
                        . ($invoice->due_date ? ', due ' . $invoice->due_date->format('j F Y') : '')
                        . '. Open the parent portal to view and pay it.',
                    '/parent/invoices',
                    'invoice:' . $invoice->id . ':issued',
                    ['invoice_id' => $invoice->id, 'student_id' => $student->id],
                );
            }
        });
    }

    /**
     * School-uploaded document: notify as modelled — linked student
     * documents go to the parent + student login; general
     * access_level=parents documents go to all parents; application
     * documents are emailed to the applicant. The uploader is excluded.
     */
    public function documentUploaded(Document $document): void
    {
        $this->safely(function () use ($document) {
            $title = 'New document: ' . ($document->title ?: 'School document');
            $body = 'A new document "' . ($document->title ?: 'School document')
                . '" has been added to the portal for you to view or download.';

            if ($document->student_id) {
                $student = $document->student()->first();
                if (!$student) {
                    return;
                }
                foreach ($this->familyUsers($student, includeStudent: true) as $user) {
                    if ($user->id === $document->uploaded_by) {
                        continue;
                    }
                    $this->notify(
                        $user,
                        'documents',
                        'document_uploaded',
                        $title,
                        $body,
                        $user->role === 'student' ? '/student/documents' : '/parent/documents',
                        'document:' . $document->id . ':uploaded',
                        ['document_id' => $document->id, 'student_id' => $student->id],
                    );
                }

                return;
            }

            if ($document->application_id) {
                $application = Application::find($document->application_id);
                if ($application?->applicant_email) {
                    $this->guestEmail(
                        $application->applicant_email,
                        $title . ' — ' . $this->schoolName(),
                        'Dear ' . $application->applicant_name . ",\n\n" . $body
                            . ' It relates to application ' . $application->application_number . '.',
                        '/admissions/track',
                    );
                }

                return;
            }

            if ($document->access_level === 'parents') {
                $parents = User::query()->where('role', 'parent')
                    ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'disabled'))
                    ->when($document->uploaded_by, fn ($q) => $q->where('id', '!=', $document->uploaded_by))
                    ->orderBy('id')->cursor();
                foreach ($parents as $user) {
                    $this->notify(
                        $user,
                        'documents',
                        'document_uploaded',
                        $title,
                        $body,
                        '/parent/documents',
                        'document:' . $document->id . ':uploaded',
                        ['document_id' => $document->id],
                    );
                }
            }
        });
    }

    /**
     * Enabled users for a set of ids (nulls/duplicates removed).
     *
     * @return iterable<User>
     */
    private function usersByIds($ids): iterable
    {
        $ids = collect($ids)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'disabled'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Notification delivery must never fail the business operation
     * that triggered it (a settled payment stays settled even if the
     * mail queue is down). Announcement fan-out is the exception: it
     * runs as a queued job where a failure should retry.
     */
    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::warning('Notification delivery failed', ['error' => $e->getMessage()]);
        }
    }

    private function schoolName(): string
    {
        $name = SchoolSetting::current()->school_name;

        return $name && $name !== 'SchoolName' ? $name : 'School';
    }
}

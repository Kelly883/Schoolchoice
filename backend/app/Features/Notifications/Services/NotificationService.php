<?php

namespace App\Features\Notifications\Services;

use App\Mail\NotificationMail;
use App\Models\Announcement;
use App\Models\Assignment;
use App\Models\Submission;
use App\Models\Application;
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
     * parents of one class). Runs from a queued job so a large audience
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
                $user->role === 'teacher' ? '/teacher' : '/parent/announcements',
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
                $parentIds = Student::query()
                    ->where('class_id', $announcement->class_id)
                    ->whereNotNull('parent_id')
                    ->pluck('parent_id')
                    ->unique();
                $userIds = ParentModel::query()
                    ->whereIn('id', $parentIds)
                    ->pluck('user_id');
                $query->whereIn('id', $userIds);
                break;
            default: // all
                $query->whereIn('role', ['parent', 'teacher']);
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

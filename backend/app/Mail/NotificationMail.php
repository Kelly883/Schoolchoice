<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Queued email mirror of an in-app notification (payment receipt,
 * admissions status, announcement, message). The action link is made
 * absolute against FRONTEND_URL; relative paths only, never a raw
 * caller-supplied URL.
 */
class NotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $actionUrl;

    public function __construct(
        public string $subjectLine,
        public string $bodyText,
        public string $schoolName,
        ?string $actionPath = null,
    ) {
        $this->actionUrl = $actionPath !== null && str_starts_with($actionPath, '/')
            ? rtrim((string) config('app.frontend_url'), '/') . $actionPath
            : '';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notification');
    }
}

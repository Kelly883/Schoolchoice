<?php

namespace App\Jobs;

use App\Features\Notifications\Services\NotificationService;
use App\Models\Announcement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Fans a published announcement out to its audience (in-app + queued
 * mail per recipient preferences). Dispatched on publish; delayed
 * until published_at for scheduled announcements. Delivery dedupes on
 * (user, announcement), so retries/re-publishes never double-notify.
 */
class DispatchAnnouncementNotificationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $announcementId) {}

    public function handle(NotificationService $notifications): void
    {
        $announcement = Announcement::find($this->announcementId);
        if ($announcement) {
            $notifications->announcementPublished($announcement);
        }
    }
}

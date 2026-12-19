<?php

namespace Tests\Feature;

use App\Features\Gallery\Services\VideoEmbed;
use App\Features\Notifications\Services\NotificationService;
use App\Features\Payments\Services\PaymentService;
use App\Jobs\DispatchAnnouncementNotificationsJob;
use App\Mail\NotificationMail;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Gallery;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PRD gap chunks 3+4: public-site completeness (testimonials,
 * WhatsApp/map settings, gallery video allowlist) and notifications
 * (preferences, ownership, preference-respecting delivery, dedupe).
 */
class PublicSiteNotificationsTest extends TestCase
{
    // ------------------------------------------------------------------
    // Testimonials
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function testimonials_admin_crud_publish_flag_and_sort_order(): void
    {
        $admin = $this->makeUser('school_admin');
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Nothing seeded: public list starts empty (section hides).
        $this->getJson('/api/v1/testimonials')->assertOk()->assertJsonPath('data', []);

        $second = $this->withHeaders($headers)->postJson('/api/v1/admin/testimonials', [
            'author_name' => 'Mrs Bello',
            'author_role' => 'Parent, Primary 4',
            'quote' => 'Teachers know my child well.',
            'is_published' => true,
            'sort_order' => 2,
        ])->assertCreated()->json('data');

        $first = $this->withHeaders($headers)->postJson('/api/v1/admin/testimonials', [
            'author_name' => 'Mr Okafor',
            'quote' => 'A calm, well-run school.',
            'is_published' => true,
            'sort_order' => 1,
        ])->assertCreated()->json('data');

        $draft = $this->withHeaders($headers)->postJson('/api/v1/admin/testimonials', [
            'author_name' => 'Unpublished Person',
            'quote' => 'Not yet approved.',
        ])->assertCreated()->json('data');
        $this->assertFalse($draft['is_published']);

        // Public: published only, sort order honoured.
        $public = $this->getJson('/api/v1/testimonials')->assertOk()->json('data');
        $this->assertSame([$first['id'], $second['id']], array_column($public, 'id'));

        // Unpublish hides it again; update + delete work.
        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/testimonials/{$first['id']}", ['is_published' => false])
            ->assertOk()->assertJsonPath('data.is_published', false);
        $public = $this->getJson('/api/v1/testimonials')->assertOk()->json('data');
        $this->assertSame([$second['id']], array_column($public, 'id'));

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/testimonials/{$second['id']}")->assertOk();
        $this->getJson('/api/v1/testimonials')->assertOk()->assertJsonPath('data', []);

        // Parents cannot manage testimonials.
        $parent = $this->makeUser('parent');
        $this->withHeader('Authorization', 'Bearer ' . $this->createToken($parent))
            ->postJson('/api/v1/admin/testimonials', [
                'author_name' => 'X', 'quote' => 'Y',
            ])->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Settings: WhatsApp + map
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function whatsapp_and_map_settings_are_validated_and_derived(): void
    {
        $admin = $this->makeUser('super_admin');
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];
        $base = ['school_name' => 'Test School'];

        // Unset: derived URLs are null (CTA/map hidden).
        $settings = $this->getJson('/api/v1/settings/school')->assertOk()->json('data');
        $this->assertNull($settings['whatsapp_url']);
        $this->assertNull($settings['map_embed_url']);

        // Formatted input normalises to international format.
        $updated = $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base,
            'address' => '1 School Road, Lagos',
            'whatsapp_number' => '+234 801-234-5678',
        ])->assertOk()->json('data');
        $this->assertSame('+2348012345678', $updated['whatsapp_number']);
        $this->assertSame('https://wa.me/2348012345678', $updated['whatsapp_url']);
        // Address-only map embed/link, keyless.
        $this->assertStringContainsString('google.com/maps?q=', $updated['map_embed_url']);
        $this->assertStringContainsString('output=embed', $updated['map_embed_url']);
        $this->assertStringContainsString('google.com/maps/search/', $updated['map_link_url']);

        // Local-format number without country code is rejected.
        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base, 'whatsapp_number' => '08012345678',
        ])->assertStatus(422)->assertJsonValidationErrors('whatsapp_number');

        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base, 'whatsapp_number' => 'not-a-number',
        ])->assertStatus(422)->assertJsonValidationErrors('whatsapp_number');

        // Coordinates: range-checked and both-or-neither; they win
        // over the address in the derived map URLs.
        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base, 'map_latitude' => 6.5244,
        ])->assertStatus(422)->assertJsonValidationErrors('map_longitude');

        $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base, 'map_latitude' => 91, 'map_longitude' => 3.3792,
        ])->assertStatus(422)->assertJsonValidationErrors('map_latitude');

        $updated = $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base, 'map_latitude' => 6.5244, 'map_longitude' => 3.3792,
        ])->assertOk()->json('data');
        $this->assertStringContainsString('6.5244000%2C3.3792000', $updated['map_embed_url']);

        // Clearing WhatsApp hides the CTA again.
        $updated = $this->withHeaders($headers)->putJson('/api/v1/admin/settings/school', [
            ...$base, 'whatsapp_number' => null,
        ])->assertOk()->json('data');
        $this->assertNull($updated['whatsapp_url']);
    }

    // ------------------------------------------------------------------
    // Gallery video
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function gallery_video_items_use_allowlisted_embeds_only(): void
    {
        Storage::fake('public');
        $admin = $this->makeUser('school_admin');
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/gallery', [
            'title' => 'Sports day film',
            'media_type' => 'video',
            'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10',
        ])->assertCreated()->json('data');
        $this->assertSame('video', $created['media_type']);
        $this->assertNull($created['image_url']);
        $this->assertSame(
            'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
            $created['video_embed_url']
        );

        $vimeo = $this->withHeaders($headers)->postJson('/api/v1/admin/gallery', [
            'title' => 'Concert',
            'media_type' => 'video',
            'video_url' => 'https://vimeo.com/123456789',
        ])->assertCreated()->json('data');
        $this->assertSame('https://player.vimeo.com/video/123456789', $vimeo['video_embed_url']);

        // Everything outside the allowlist is rejected.
        foreach ([
            'https://evil.example.com/watch?v=dQw4w9WgXcQ',
            'https://youtube.com.evil.example.com/watch?v=dQw4w9WgXcQ',
            'http://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v=../../etc',
            'javascript:alert(1)',
            'https://vimeo.com/not-a-number',
        ] as $bad) {
            $this->withHeaders($headers)->postJson('/api/v1/admin/gallery', [
                'title' => 'Bad', 'media_type' => 'video', 'video_url' => $bad,
            ])->assertStatus(422)->assertJsonValidationErrors('video_url');
        }

        // Video without a URL, and image without an image, both fail.
        $this->withHeaders($headers)->postJson('/api/v1/admin/gallery', [
            'title' => 'No URL', 'media_type' => 'video',
        ])->assertStatus(422)->assertJsonValidationErrors('video_url');
        $this->withHeaders($headers)->postJson('/api/v1/admin/gallery', [
            'title' => 'No image', 'media_type' => 'image',
        ])->assertStatus(422)->assertJsonValidationErrors('image');

        // Public gallery carries the embed; switching video -> image
        // without an image is rejected, with one it clears the video.
        $public = $this->getJson('/api/v1/gallery')->assertOk()->json('data');
        $this->assertNotEmpty(array_filter($public, fn ($i) => $i['video_embed_url']));

        $this->withHeaders($headers)->putJson("/api/v1/admin/gallery/{$created['id']}", [
            'media_type' => 'image',
        ])->assertStatus(422)->assertJsonValidationErrors('image');

        $switched = $this->withHeaders($headers)->call(
            'POST',
            "/api/v1/admin/gallery/{$created['id']}",
            ['_method' => 'PUT', 'media_type' => 'image'],
            [],
            ['image' => UploadedFile::fake()->image('poster.jpg')],
            ['HTTP_AUTHORIZATION' => $headers['Authorization'], 'HTTP_ACCEPT' => 'application/json'],
        )->assertOk()->json('data');
        $this->assertSame('image', $switched['media_type']);
        $this->assertNull($switched['video_url']);
        $this->assertNotNull($switched['image_url']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function video_embed_allowlist_unit_shapes(): void
    {
        $this->assertSame(
            'https://www.youtube-nocookie.com/embed/abcDEF123_-',
            VideoEmbed::embedUrl('https://youtu.be/abcDEF123_-?si=xyz')
        );
        $this->assertSame(
            'https://www.youtube-nocookie.com/embed/abcDEF123_-',
            VideoEmbed::embedUrl('https://www.youtube.com/shorts/abcDEF123_-')
        );
        $this->assertNull(VideoEmbed::embedUrl('https://user:pass@www.youtube.com/watch?v=abcDEF123_-'));
        $this->assertNull(VideoEmbed::embedUrl('https://www.youtube.com:8443/watch?v=abcDEF123_-'));
        $this->assertNull(VideoEmbed::embedUrl(null));
        $this->assertNull(VideoEmbed::embedUrl(''));
    }

    // ------------------------------------------------------------------
    // Preferences + ownership
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function notification_preferences_defaults_update_and_ownership(): void
    {
        // Unauthenticated access is rejected.
        $this->getJson('/api/v1/notifications/preferences')->assertUnauthorized();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();

        $parent = $this->makeUser('parent');
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($parent)];

        $prefs = $this->withHeaders($headers)
            ->getJson('/api/v1/notifications/preferences')->assertOk()->json('data');
        $this->assertSame(NotificationPreference::CATEGORIES, array_column($prefs, 'category'));
        foreach ($prefs as $row) {
            $this->assertTrue($row['email_enabled']);
            $this->assertTrue($row['in_app_enabled']);
        }

        $updated = $this->withHeaders($headers)->putJson('/api/v1/notifications/preferences', [
            'preferences' => [
                ['category' => 'announcements', 'email_enabled' => false, 'in_app_enabled' => true],
                ['category' => 'messages', 'email_enabled' => false, 'in_app_enabled' => false],
            ],
        ])->assertOk()->json('data');
        $byCategory = collect($updated)->keyBy('category');
        $this->assertFalse($byCategory['announcements']['email_enabled']);
        $this->assertTrue($byCategory['announcements']['in_app_enabled']);
        $this->assertFalse($byCategory['messages']['in_app_enabled']);
        $this->assertTrue($byCategory['payments']['email_enabled']);

        // Unknown category rejected; unauthenticated rejected.
        $this->withHeaders($headers)->putJson('/api/v1/notifications/preferences', [
            'preferences' => [
                ['category' => 'marketing', 'email_enabled' => true, 'in_app_enabled' => true],
            ],
        ])->assertStatus(422);

        // Another user's preferences/notifications are untouched/invisible.
        $other = $this->makeUser('parent');
        $otherHeaders = ['Authorization' => 'Bearer ' . $this->createToken($other)];
        $otherPrefs = $this->withHeaders($otherHeaders)
            ->getJson('/api/v1/notifications/preferences')->assertOk()->json('data');
        $this->assertTrue(collect($otherPrefs)->firstWhere('category', 'announcements')['email_enabled']);

        $mine = Notification::create([
            'user_id' => $parent->id, 'type' => 'announcement', 'category' => 'announcements',
            'title' => 'Mine', 'body' => 'Body',
        ]);
        $this->withHeaders($otherHeaders)
            ->postJson("/api/v1/notifications/{$mine->id}/read")->assertNotFound();
        $list = $this->withHeaders($otherHeaders)->getJson('/api/v1/notifications')
            ->assertOk()->json();
        $this->assertSame([], $list['data']);
        $this->assertSame(0, $list['unread_count']);

        // Owner list/read/read-all + unread count.
        Notification::create([
            'user_id' => $parent->id, 'type' => 'announcement', 'category' => 'announcements',
            'title' => 'Second', 'body' => 'Body',
        ]);
        // Email-only delivery row never shows in-app or in the count.
        Notification::create([
            'user_id' => $parent->id, 'type' => 'announcement', 'category' => 'announcements',
            'title' => 'Hidden', 'body' => 'Body', 'in_app_visible' => false,
        ]);
        $list = $this->withHeaders($headers)->getJson('/api/v1/notifications')->assertOk()->json();
        $this->assertCount(2, $list['data']);
        $this->assertSame(2, $list['unread_count']);

        $this->withHeaders($headers)->postJson("/api/v1/notifications/{$mine->id}/read")
            ->assertOk()->assertJsonPath('unread_count', 1);
        $this->withHeaders($headers)->getJson('/api/v1/notifications/unread-count')
            ->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->withHeaders($headers)->postJson('/api/v1/notifications/read-all')
            ->assertOk()->assertJsonPath('unread_count', 0);
    }

    // ------------------------------------------------------------------
    // Delivery: preferences + dedupe
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function delivery_respects_preferences_and_dedupes(): void
    {
        Mail::fake();
        $service = app(NotificationService::class);
        $user = $this->makeUser('parent');

        // Defaults: in-app + email, deduped on repeat.
        $service->notify($user, 'announcements', 'announcement', 'Hello', 'Body', '/parent/announcements', 'announcement:1');
        $service->notify($user, 'announcements', 'announcement', 'Hello', 'Body', '/parent/announcements', 'announcement:1');
        $this->assertSame(1, Notification::where('user_id', $user->id)->count());
        Mail::assertQueued(NotificationMail::class, 1);

        // Email off, in-app on: record visible, no mail.
        NotificationPreference::create([
            'user_id' => $user->id, 'category' => 'payments',
            'email_enabled' => false, 'in_app_enabled' => true,
        ]);
        $service->notify($user, 'payments', 'payment_receipt', 'Paid', 'Body', null, 'payment:1:receipt');
        Mail::assertQueued(NotificationMail::class, 1);
        $this->assertTrue(Notification::where('dedupe_key', 'payment:1:receipt')->first()->in_app_visible);

        // In-app off, email on: mail sent, row hidden from the list.
        NotificationPreference::create([
            'user_id' => $user->id, 'category' => 'messages',
            'email_enabled' => true, 'in_app_enabled' => false,
        ]);
        $service->notify($user, 'messages', 'message', 'Msg', 'Body', null, 'message:1');
        Mail::assertQueued(NotificationMail::class, 2);
        $this->assertFalse(Notification::where('dedupe_key', 'message:1')->first()->in_app_visible);

        // Both off: nothing sent/shown, but the dedupe row is kept so
        // re-enabling later does not replay the old event.
        NotificationPreference::create([
            'user_id' => $user->id, 'category' => 'admissions',
            'email_enabled' => false, 'in_app_enabled' => false,
        ]);
        $service->notify($user, 'admissions', 'admissions_status', 'Adm', 'Body', null, 'admissions:1');
        Mail::assertQueued(NotificationMail::class, 2);
        NotificationPreference::where('user_id', $user->id)->where('category', 'admissions')
            ->update(['email_enabled' => true, 'in_app_enabled' => true]);
        $service->notify($user, 'admissions', 'admissions_status', 'Adm', 'Body', null, 'admissions:1');
        Mail::assertQueued(NotificationMail::class, 2);
        $this->assertSame(1, Notification::where('dedupe_key', 'admissions:1')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function payment_receipt_notification_fires_once_on_success(): void
    {
        Mail::fake();
        $parent = $this->makeUser('parent');
        $invoice = Invoice::create([
            'amount' => 10000, 'status' => 'pending', 'description' => 'Tuition',
        ]);
        $payment = Payment::create([
            'user_id' => $parent->id,
            'invoice_id' => $invoice->id,
            'amount' => 10000,
            'currency' => 'NGN',
            'gateway' => 'paystack',
            'gateway_reference' => 'PAY-NOTIFY-1',
            'status' => 'pending',
        ]);
        $gateway = [
            'outcome' => 'success',
            'amount_kobo' => 1000000,
            'currency' => 'NGN',
            'reference' => 'PAY-NOTIFY-1',
            'raw' => ['status' => 'success'],
        ];

        $payments = app(PaymentService::class);
        $payments->reconcile($payment, $gateway, 'verify', $parent->id);
        // Webhook replay of the same success: no second notification.
        $payments->reconcile($payment->fresh(), $gateway, 'webhook', null);

        $this->assertSame('successful', $payment->fresh()->status);
        $notifications = Notification::where('user_id', $parent->id)
            ->where('category', 'payments')->get();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('NGN 10,000.00', $notifications->first()->title);
        $this->assertStringContainsString('Receipt number:', $notifications->first()->body);
        Mail::assertQueued(NotificationMail::class, 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admissions_status_change_notifies_account_holder_and_guest(): void
    {
        Mail::fake();
        $admin = $this->makeUser('school_admin');
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        // Applicant with an account: in-app + email, once per change;
        // re-saving the same status notifies nobody.
        $parent = $this->makeUser('parent');
        $application = Application::create([
            'applicant_name' => 'Parent One',
            'applicant_email' => $parent->email,
            'applicant_phone' => '08010000000',
            'child_dob' => '2016-01-01',
            'child_gender' => 'female',
            'child_name' => 'Child One',
            'status' => 'pending',
            'application_number' => 'APP-NOTIFY-1',
            'submitted_at' => now(),
        ]);
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$application->id}/status", [
                'status' => 'under_review',
            ])->assertOk();
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$application->id}/status", [
                'status' => 'under_review',
            ])->assertOk();

        $this->assertSame(1, Notification::where('user_id', $parent->id)
            ->where('category', 'admissions')->count());
        Mail::assertQueued(NotificationMail::class, 1);

        // Applicant without an account: direct email, no in-app row.
        $guest = Application::create([
            'applicant_name' => 'Guest Parent',
            'applicant_email' => 'guest-applicant@example.com',
            'applicant_phone' => '08010000001',
            'child_dob' => '2016-01-01',
            'child_gender' => 'male',
            'child_name' => 'Child Two',
            'status' => 'pending',
            'application_number' => 'APP-NOTIFY-2',
            'submitted_at' => now(),
        ]);
        $this->withHeaders($headers)
            ->patchJson("/api/v1/admissions/applications/{$guest->id}/status", [
                'status' => 'under_review',
            ])->assertOk();
        Mail::assertQueued(NotificationMail::class, 2);
        Mail::assertQueued(NotificationMail::class, fn ($mail) => $mail->hasTo('guest-applicant@example.com'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function announcement_publish_notifies_audience_once_and_respects_prefs(): void
    {
        Mail::fake();
        Queue::fake([DispatchAnnouncementNotificationsJob::class]);
        $admin = $this->makeUser('school_admin');
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        $parentA = $this->makeUser('parent');
        $parentB = $this->makeUser('parent');
        $teacher = $this->makeUser('teacher');
        NotificationPreference::create([
            'user_id' => $parentB->id, 'category' => 'announcements',
            'email_enabled' => false, 'in_app_enabled' => true,
        ]);

        // Draft: no job. Publish via update: job queued.
        $created = $this->withHeaders($headers)->postJson('/api/v1/admin/announcements', [
            'title' => 'Sports day', 'content' => 'Friday, bring hats.',
            'audience' => 'parents', 'is_published' => false,
        ])->assertCreated()->json('data');
        Queue::assertNothingPushed();

        $this->withHeaders($headers)->putJson("/api/v1/admin/announcements/{$created['id']}", [
            'is_published' => true,
        ])->assertOk();
        Queue::assertPushed(DispatchAnnouncementNotificationsJob::class, 1);

        // Run delivery twice (retry/re-publish): parents notified once,
        // teacher not in audience, publisher not notified, email pref
        // honoured for parent B.
        $announcement = Announcement::find($created['id']);
        $service = app(NotificationService::class);
        $service->announcementPublished($announcement);
        $service->announcementPublished($announcement);

        $this->assertSame(1, Notification::where('user_id', $parentA->id)->count());
        $this->assertSame(1, Notification::where('user_id', $parentB->id)->count());
        $this->assertSame(0, Notification::where('user_id', $teacher->id)->count());
        $this->assertSame(0, Notification::where('user_id', $admin->id)->count());
        Mail::assertQueued(NotificationMail::class, 1);
        Mail::assertQueued(NotificationMail::class, fn ($mail) => $mail->hasTo($parentA->email));

        // Scheduled announcement: job is delayed until publish time,
        // and early delivery is a no-op.
        $scheduled = $this->withHeaders($headers)->postJson('/api/v1/admin/announcements', [
            'title' => 'Later', 'content' => 'Next week.',
            'audience' => 'all', 'is_published' => true,
            'published_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('data');
        Queue::assertPushed(DispatchAnnouncementNotificationsJob::class, function ($job) {
            return $job->delay !== null;
        });
        $service->announcementPublished(Announcement::find($scheduled['id']));
        $this->assertSame(0, Notification::where('dedupe_key', 'announcement:' . $scheduled['id'])->count());

        // Class audience: only parents of children in that class.
        $class = SchoolClass::create(['name' => 'Primary 3']);
        $classParent = $this->makeUser('parent');
        $parentProfile = ParentModel::create(['user_id' => $classParent->id]);
        Student::create([
            'admission_number' => 'ADM-NOTIFY-1',
            'first_name' => 'Kid', 'last_name' => 'One',
            'date_of_birth' => '2016-01-01', 'gender' => 'female',
            'class_id' => $class->id, 'parent_id' => $parentProfile->id,
            'status' => 'active',
        ]);
        $classAnnouncement = Announcement::create([
            'title' => 'Class trip', 'content' => 'Permission slips.',
            'audience' => 'class', 'class_id' => $class->id,
            'published_by' => $admin->id, 'is_published' => true,
            'published_at' => now(),
        ]);
        $service->announcementPublished($classAnnouncement);
        $this->assertSame(1, Notification::where('user_id', $classParent->id)->count());
        $this->assertSame(1, Notification::where('user_id', $parentA->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function new_message_notifies_recipient(): void
    {
        Mail::fake();
        $admin = $this->makeUser('school_admin');
        $parent = $this->makeUser('parent');
        ParentModel::create(['user_id' => $parent->id]);
        $headers = ['Authorization' => 'Bearer ' . $this->createToken($admin)];

        $this->withHeaders($headers)->postJson('/api/v1/admin/messages', [
            'subject' => 'Fee reminder',
            'body' => 'Please see the portal.',
            'recipient_id' => $parent->id,
        ])->assertCreated();

        $notification = Notification::where('user_id', $parent->id)
            ->where('category', 'messages')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('Fee reminder', $notification->title);
        $this->assertSame('/parent/messages', $notification->action_url);
        Mail::assertQueued(NotificationMail::class, 1);
    }

    // ------------------------------------------------------------------

    private function makeUser(string $role): User
    {
        return User::factory()->create(['role' => $role]);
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

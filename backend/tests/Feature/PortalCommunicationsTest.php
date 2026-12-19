<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Announcement;
use App\Models\Event;
use App\Models\Gallery;
use App\Models\Message;
use App\Models\News;
use App\Models\ParentModel;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Term;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Communications domain: announcements (audience scoping), parent <->
 * school message threads (IDOR + read state), events/news/gallery
 * admin CRUD feeding the public endpoints, upload validation, RBAC,
 * and the parent calendar.
 */
class PortalCommunicationsTest extends TestCase
{
    // ------------------------------------------------------------------
    // Announcements
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_feed_is_scoped_by_audience_and_publish_state(): void
    {
        $admin = $this->makeUser('school_admin');
        $ownClass = SchoolClass::create(['name' => 'Primary 3', 'section' => 'A']);
        $otherClass = SchoolClass::create(['name' => 'Primary 4', 'section' => 'A']);
        [, $parentToken] = $this->makeParent($ownClass->id);

        $mk = fn (array $attrs) => Announcement::create([
            'title' => 'Notice',
            'content' => 'Body',
            'audience' => 'all',
            'published_by' => $admin->id,
            'is_published' => true,
            'published_at' => now()->subHour(),
            ...$attrs,
        ]);

        $all = $mk(['title' => 'For everyone']);
        $parents = $mk(['title' => 'For parents', 'audience' => 'parents']);
        $own = $mk(['title' => 'Own class', 'audience' => 'class', 'class_id' => $ownClass->id]);
        $mk(['title' => 'Other class', 'audience' => 'class', 'class_id' => $otherClass->id]);
        $mk(['title' => 'Draft', 'is_published' => false, 'published_at' => null]);
        $mk(['title' => 'Scheduled', 'published_at' => now()->addDay()]);
        $mk(['title' => 'Expired', 'expires_at' => now()->subMinute()]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/announcements')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertEqualsCanonicalizing(
            ['For everyone', 'For parents', 'Own class'],
            $titles
        );
        $this->assertSame(
            'Primary 3 A',
            collect($response->json('data'))->firstWhere('id', $own->id)['class_name']
        );
        $this->assertNotNull($all->id);
        $this->assertNotNull($parents->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_without_children_sees_no_class_announcements(): void
    {
        $class = SchoolClass::create(['name' => 'JSS 1']);
        [, $parentToken] = $this->makeParent(null);
        Announcement::create([
            'title' => 'Class only',
            'content' => 'Body',
            'audience' => 'class',
            'class_id' => $class->id,
            'is_published' => true,
            'published_at' => now(),
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/announcements')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_announcement_crud_and_class_targeting_validation(): void
    {
        $admin = $this->makeUser('super_admin');
        $token = $this->createToken($admin);
        $class = SchoolClass::create(['name' => 'Primary 1', 'section' => 'B']);

        // Class audience without a class is rejected.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/announcements', [
                'title' => 'Trip',
                'content' => 'Bring hats',
                'audience' => 'class',
                'is_published' => true,
            ])->assertStatus(422)->assertJsonValidationErrors('class_id');

        $created = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/admin/announcements', [
                'title' => 'Trip',
                'content' => 'Bring hats',
                'audience' => 'class',
                'class_id' => $class->id,
                'is_published' => true,
            ])->assertCreated()
            ->assertJsonPath('data.audience', 'class')
            ->assertJsonPath('data.class_name', 'Primary 1 B');
        $id = $created->json('data.id');
        $this->assertNotNull($created->json('data.published_at'));

        // Switching audience away from class clears the target.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson("/api/v1/admin/announcements/{$id}", ['audience' => 'all'])
            ->assertOk()
            ->assertJsonPath('data.class_id', null);

        $classes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/announcement-classes')
            ->assertOk()->json('data');
        $this->assertContains($class->id, collect($classes)->pluck('id')->all());

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson("/api/v1/admin/announcements/{$id}")
            ->assertOk();
        $this->assertDatabaseMissing('announcements', ['id' => $id]);
    }

    // ------------------------------------------------------------------
    // Messages
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function message_thread_flow_with_read_state_both_sides(): void
    {
        $admin = $this->makeUser('school_admin');
        $adminToken = $this->createToken($admin);
        [$parent, $parentToken] = $this->makeParent(null);

        $created = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->postJson('/api/v1/parent/messages', [
                'subject' => 'Bus route',
                'body' => 'Has the bus route changed?',
            ])->assertCreated()
            ->assertJsonPath('data.subject', 'Bus route')
            ->assertJsonPath('data.messages.0.sender_id', $parent->id);
        $threadId = $created->json('data.id');

        // Admin inbox shows it unread; opening marks it read.
        $inbox = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/v1/admin/messages')->assertOk();
        $this->assertSame(1, $inbox->json('data.0.unread_count'));
        $this->assertSame($parent->name, $inbox->json('data.0.parent_name'));

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson("/api/v1/admin/messages/{$threadId}")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
        $this->assertNotNull(Message::find($threadId)->read_at);

        // Admin replies; parent sees it unread, then read on open.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/v1/admin/messages/{$threadId}/reply", [
                'body' => 'Yes, from Monday.',
            ])->assertCreated()
            ->assertJsonPath('data.recipient_id', $parent->id)
            ->assertJsonPath('data.thread_id', $threadId);

        $parentList = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/messages')->assertOk();
        $this->assertSame(1, $parentList->json('data.0.unread_count'));
        $this->assertSame(2, $parentList->json('data.0.message_count'));

        $thread = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson("/api/v1/parent/messages/{$threadId}")->assertOk();
        $this->assertCount(2, $thread->json('data.messages'));
        $this->assertSame(0, $thread->json('data.unread_count'));

        // Parent reply routes back to the admin side.
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->postJson("/api/v1/parent/messages/{$threadId}/reply", [
                'body' => 'Thank you.',
            ])->assertCreated()
            ->assertJsonPath('data.recipient_id', $admin->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_cannot_access_another_parents_thread(): void
    {
        $this->makeUser('school_admin');
        [, $ownerToken] = $this->makeParent(null);
        [, $intruderToken] = $this->makeParent(null);

        $threadId = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson('/api/v1/parent/messages', [
                'subject' => 'Private',
                'body' => 'For the school only',
            ])->assertCreated()->json('data.id');

        // IDOR: read, reply and mark-read are all 404 for the intruder,
        // and the thread never appears in their list.
        $this->withHeader('Authorization', 'Bearer ' . $intruderToken)
            ->getJson("/api/v1/parent/messages/{$threadId}")->assertNotFound();
        $this->withHeader('Authorization', 'Bearer ' . $intruderToken)
            ->postJson("/api/v1/parent/messages/{$threadId}/reply", ['body' => 'Hi'])
            ->assertNotFound();
        $this->withHeader('Authorization', 'Bearer ' . $intruderToken)
            ->postJson("/api/v1/parent/messages/{$threadId}/read")->assertNotFound();
        $this->withHeader('Authorization', 'Bearer ' . $intruderToken)
            ->getJson('/api/v1/parent/messages')
            ->assertOk()
            ->assertJsonPath('data', []);
        $this->assertDatabaseCount('messages', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_can_start_a_thread_with_a_parent(): void
    {
        $admin = $this->makeUser('school_admin');
        $adminToken = $this->createToken($admin);
        [$parent, $parentToken] = $this->makeParent(null);
        $teacher = $this->makeUser('teacher');

        // Recipient must be a parent.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/messages', [
                'subject' => 'Hello',
                'body' => 'Body',
                'recipient_id' => $teacher->id,
            ])->assertStatus(422)->assertJsonValidationErrors('recipient_id');

        $parents = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/v1/admin/messages/parents')->assertOk()->json('data');
        $this->assertContains($parent->id, collect($parents)->pluck('id')->all());
        $this->assertNotContains($teacher->id, collect($parents)->pluck('id')->all());

        $threadId = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/messages', [
                'subject' => 'Report cards',
                'body' => 'Ready on Friday.',
                'recipient_id' => $parent->id,
            ])->assertCreated()->json('data.id');

        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->postJson("/api/v1/parent/messages/{$threadId}/reply", ['body' => 'Noted'])
            ->assertCreated()
            ->assertJsonPath('data.recipient_id', $admin->id);
    }

    // ------------------------------------------------------------------
    // Events / news / gallery admin CRUD + public visibility
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_event_crud_feeds_public_endpoints_and_calendar(): void
    {
        Storage::fake('public');
        $adminToken = $this->createToken($this->makeUser('school_admin'));
        [, $parentToken] = $this->makeParent(null);

        $created = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post('/api/v1/admin/events', [
                'title' => 'Open Day',
                'description' => 'Visit us',
                'event_date' => now()->addDays(7)->toDateTimeString(),
                'location' => 'Main Hall',
                'is_public' => '1',
                'image' => UploadedFile::fake()->image('open-day.jpg', 800, 600),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Open Day');
        $id = $created->json('data.id');
        $imagePath = $created->json('data.image_path');
        $this->assertNotNull($imagePath);
        Storage::disk('public')->assertExists($imagePath);

        // Public + calendar visibility.
        $this->getJson('/api/v1/events')->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/calendar')->assertOk()
            ->assertJsonPath('data.events.0.id', $id);

        // Making it internal removes it from both.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->putJson("/api/v1/admin/events/{$id}", ['is_public' => false])
            ->assertOk()->assertJsonPath('data.is_public', false);
        $this->getJson('/api/v1/events')->assertOk()->assertJsonPath('data', []);
        $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/calendar')->assertOk()
            ->assertJsonPath('data.events', []);

        // Delete cleans up the uploaded file.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->deleteJson("/api/v1/admin/events/{$id}")->assertOk();
        Storage::disk('public')->assertMissing($imagePath);
        $this->assertDatabaseMissing('events', ['id' => $id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_calendar_includes_term_dates(): void
    {
        [, $parentToken] = $this->makeParent(null);
        $session = AcademicSession::create([
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'is_current' => true,
        ]);
        Term::create([
            'academic_session_id' => $session->id,
            'name' => 'Harmattan Term',
            'start_date' => now()->subDays(10)->toDateString(),
            'end_date' => now()->addDays(60)->toDateString(),
            'is_current' => true,
        ]);
        Event::create([
            'title' => 'Sports Day',
            'event_date' => now()->addDays(14),
            'is_public' => true,
        ]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $parentToken)
            ->getJson('/api/v1/parent/calendar')->assertOk();

        $term = collect($response->json('data.terms'))->firstWhere('name', 'Harmattan Term');
        $this->assertNotNull($term);
        $this->assertSame('2026/2027', $term['academic_session_name']);
        $this->assertContains(
            'Sports Day',
            collect($response->json('data.events'))->pluck('title')->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_news_crud_slug_and_public_visibility(): void
    {
        Storage::fake('public');
        $adminToken = $this->createToken($this->makeUser('school_admin'));

        $created = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post('/api/v1/admin/news', [
                'title' => 'Term Starts!',
                'content' => 'Welcome back.',
                'category' => 'Announcements',
                'is_published' => '1',
                'image' => UploadedFile::fake()->image('term.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'term-starts')
            ->assertJsonPath('data.is_published', true);
        $id = $created->json('data.id');
        $this->assertStringContainsString('/storage/news/', $created->json('data.featured_image'));

        $this->getJson('/api/v1/news')->assertOk()
            ->assertJsonPath('data.0.slug', 'term-starts');
        $this->getJson('/api/v1/news/term-starts')->assertOk()
            ->assertJsonPath('data.title', 'Term Starts!');

        // Duplicate titles get distinct slugs; drafts stay private.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/news', [
                'title' => 'Term Starts!',
                'content' => 'Draft copy',
                'is_published' => false,
            ])->assertCreated()->assertJsonPath('data.slug', 'term-starts-2');
        $this->getJson('/api/v1/news/term-starts-2')->assertNotFound();

        // Future publish date + published is rejected (no early leak).
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/news', [
                'title' => 'Future',
                'content' => 'Later',
                'is_published' => true,
                'published_at' => now()->addDay()->toDateTimeString(),
            ])->assertStatus(422)->assertJsonValidationErrors('published_at');

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->deleteJson("/api/v1/admin/news/{$id}")->assertOk();
        $this->assertDatabaseMissing('news', ['id' => $id]);
        $this->assertSame([], Storage::disk('public')->allFiles('news'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_gallery_crud_upload_replace_and_delete_cleanup(): void
    {
        Storage::fake('public');
        $adminToken = $this->createToken($this->makeUser('school_admin'));

        $created = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post('/api/v1/admin/gallery', [
                'title' => 'Science Fair',
                'caption' => 'Winners',
                'category' => 'Events',
                'is_featured' => '1',
                'image' => UploadedFile::fake()->image('fair.png', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.is_featured', true);
        $id = $created->json('data.id');
        $firstUrl = $created->json('data.image_url');
        $this->assertStringContainsString('/storage/gallery/', $firstUrl);

        $this->getJson('/api/v1/gallery')->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/gallery/featured')->assertOk()
            ->assertJsonPath('data.0.id', $id);

        // Replacing the image removes the old file.
        $updated = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post("/api/v1/admin/gallery/{$id}", [
                '_method' => 'PUT',
                'title' => 'Science Fair 2026',
                'image' => UploadedFile::fake()->image('fair2.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Science Fair 2026');
        $this->assertNotSame($firstUrl, $updated->json('data.image_url'));
        $this->assertCount(1, Storage::disk('public')->allFiles('gallery'));

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->deleteJson("/api/v1/admin/gallery/{$id}")->assertOk();
        $this->assertDatabaseMissing('gallery', ['id' => $id]);
        $this->assertSame([], Storage::disk('public')->allFiles('gallery'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function upload_validation_rejects_non_images_and_oversized_files(): void
    {
        Storage::fake('public');
        $adminToken = $this->createToken($this->makeUser('school_admin'));
        $headers = ['Accept' => 'application/json'];

        // Not an image at all.
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post('/api/v1/admin/gallery', [
                'title' => 'Bad',
                'image' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
            ], $headers)->assertStatus(422)->assertJsonValidationErrors('image');

        // Image type but over the 5 MB cap (size in KB).
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post('/api/v1/admin/news', [
                'title' => 'Huge',
                'content' => 'Body',
                'image' => UploadedFile::fake()->image('huge.jpg')->size(6000),
            ], $headers)->assertStatus(422)->assertJsonValidationErrors('image');

        // SVG is not in the allowed mime list (script-bearing format).
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->post('/api/v1/admin/events', [
                'title' => 'Vector',
                'event_date' => now()->addDay()->toDateTimeString(),
                'image' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
            ], $headers)->assertStatus(422)->assertJsonValidationErrors('image');

        $this->assertDatabaseCount('gallery', 0);
        $this->assertDatabaseCount('news', 0);
        $this->assertDatabaseCount('events', 0);
    }

    // ------------------------------------------------------------------
    // RBAC
    // ------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Test]
    public function rbac_admin_and_parent_endpoints_are_role_gated(): void
    {
        [, $parentToken] = $this->makeParent(null);
        $teacherToken = $this->createToken($this->makeUser('teacher'));
        $financeToken = $this->createToken($this->makeUser('finance_officer'));
        $adminToken = $this->createToken($this->makeUser('school_admin'));

        // Unauthenticated.
        $this->getJson('/api/v1/admin/announcements')->assertUnauthorized();
        $this->getJson('/api/v1/parent/messages')->assertUnauthorized();

        // Parents cannot use admin endpoints; staff roles other than
        // admins cannot either.
        foreach ([$parentToken, $teacherToken, $financeToken] as $token) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/announcements')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/admin/events', [
                    'title' => 'Nope',
                    'event_date' => now()->addDay()->toDateTimeString(),
                ])->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/messages')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/gallery')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/admin/news')->assertForbidden();
        }

        // Admins/teachers cannot use the parent endpoints.
        foreach ([$adminToken, $teacherToken] as $token) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/parent/announcements')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/parent/messages')->assertForbidden();
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/v1/parent/calendar')->assertForbidden();
        }

        // Nothing was created by the forbidden attempts.
        $this->assertDatabaseCount('events', 0);
        $this->assertSame(0, Announcement::count() + News::count() + Gallery::count());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeUser(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    /** @return array{0: User, 1: string} user + bearer token */
    private function makeParent(?int $classId): array
    {
        $user = $this->makeUser('parent');
        $parent = ParentModel::create(['user_id' => $user->id]);
        if ($classId !== null) {
            Student::create([
                'admission_number' => 'ADM-' . strtoupper(Str::random(8)),
                'first_name' => 'Test',
                'last_name' => 'Child',
                'date_of_birth' => '2015-01-01',
                'gender' => 'female',
                'class_id' => $classId,
                'parent_id' => $parent->id,
                'status' => 'active',
            ]);
        }

        return [$user, $this->createToken($user)];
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

<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\FeeStructure;
use App\Models\Gallery;
use App\Models\News;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Term;
use App\Models\User;
use Tests\TestCase;

class PublicEndpointsTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function health_endpoint_reports_ok(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database', 'ok');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function root_returns_200_with_security_headers(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertNotEmpty($response->headers->get('Content-Security-Policy'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function events_news_and_gallery_public_routes_work(): void
    {
        $event = Event::create([
            'title' => 'Open Day',
            'description' => 'Visit us',
            'event_date' => now()->addDays(7),
            'location' => 'Main Hall',
            'is_public' => true,
        ]);

        $article = News::create([
            'title' => 'Term Starts',
            'slug' => 'term-starts',
            'content' => 'Welcome back.',
            'published_at' => now(),
            'is_published' => true,
        ]);

        $item = Gallery::create([
            'title' => 'Science Fair',
            'image_url' => 'https://example.com/fair.jpg',
            'uploaded_at' => now(),
            'is_featured' => true,
        ]);

        $this->getJson('/api/v1/events')->assertOk()
            ->assertJsonPath('data.0.title', 'Open Day');
        $this->getJson('/api/v1/events/featured')->assertOk()
            ->assertJsonPath('data.0.id', $event->id);
        $this->getJson('/api/v1/events/' . $event->id)->assertOk()
            ->assertJsonPath('data.title', 'Open Day');
        $this->getJson('/api/v1/events/999999')->assertNotFound();

        $this->getJson('/api/v1/news')->assertOk()
            ->assertJsonPath('data.0.slug', 'term-starts');
        $this->getJson('/api/v1/news/term-starts')->assertOk()
            ->assertJsonPath('data.title', 'Term Starts');
        $this->getJson('/api/v1/news/no-such-article')->assertNotFound();

        $this->getJson('/api/v1/gallery')->assertOk()
            ->assertJsonPath('data.0.title', 'Science Fair');
        $this->getJson('/api/v1/gallery/featured')->assertOk()
            ->assertJsonPath('data.0.id', $item->id);
        $this->getJson('/api/v1/gallery/' . $item->id)->assertOk()
            ->assertJsonPath('data.title', 'Science Fair');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function public_fee_structures_expose_only_parent_facing_fields(): void
    {
        $class = SchoolClass::firstOrFail();
        FeeStructure::create([
            'name' => 'Tuition — Term 1',
            'amount' => 150000,
            'class_id' => $class->id,
            'description' => 'Term tuition',
            'is_recurring' => true,
        ]);

        $response = $this->getJson('/api/v1/fee-structures')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Tuition — Term 1')
            ->assertJsonPath('data.0.amount', '150000.00')
            ->assertJsonPath('data.0.class_name', $class->name)
            ->assertJsonPath('data.0.is_recurring', true);

        // Internal fields stay admin-only.
        $row = $response->json('data.0');
        $this->assertArrayNotHasKey('invoices_count', $row);
        $this->assertArrayNotHasKey('class_id', $row);
        $this->assertArrayNotHasKey('academic_session_id', $row);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function gallery_and_attendance_models_use_their_migration_tables(): void
    {
        $this->assertSame('gallery', (new Gallery)->getTable());
        $this->assertSame('attendance', (new Attendance)->getTable());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function contact_form_stores_message(): void
    {
        $response = $this->postJson('/api/v1/contact', [
            'name' => 'Ada Parent',
            'email' => 'Ada@Example.com',
            'phone' => '08012345678',
            'subject' => 'Admissions enquiry',
            'message' => 'Please send me the fee schedule.',
        ]);

        $response->assertCreated()->assertJsonPath('success', true);

        $this->assertDatabaseHas('contact_messages', [
            'name' => 'Ada Parent',
            'email' => 'ada@example.com',
            'subject' => 'Admissions enquiry',
            'status' => 'new',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function contact_form_validates_input(): void
    {
        $this->postJson('/api/v1/contact', [
            'name' => '',
            'email' => 'not-an-email',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('contact_messages', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function application_track_requires_matching_email(): void
    {
        Application::create([
            'applicant_name' => 'John Doe',
            'applicant_email' => 'john@example.com',
            'applicant_phone' => '08012345678',
            'child_name' => 'Jane Doe',
            'child_dob' => '2018-01-01',
            'child_gender' => 'female',
            'application_number' => 'APP-TRACKME1',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        // Number alone is not enough.
        $this->postJson('/api/v1/admissions/applications/track', ['application_number' => 'APP-TRACKME1'])
            ->assertUnprocessable();

        // Wrong email does not reveal the application.
        $this->postJson('/api/v1/admissions/applications/track', ['application_number' => 'APP-TRACKME1', 'applicant_email' => 'other@example.com'])
            ->assertNotFound();

        // Matching number + email (case-insensitive) works.
        $this->postJson('/api/v1/admissions/applications/track', ['application_number' => 'APP-TRACKME1', 'applicant_email' => 'John@Example.com'])
            ->assertOk()
            ->assertJsonPath('data.application_number', 'APP-TRACKME1')
            ->assertJsonPath('data.status', 'pending');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function seeder_is_idempotent_and_creates_no_admin_without_env(): void
    {
        // TestCase already seeded once; run twice more.
        $this->seed();
        $this->seed();

        $this->assertSame(7, Role::count());
        $this->assertSame(3, Term::count());
        $this->assertSame(14, SchoolClass::count());

        // ADMIN_EMAIL / ADMIN_PASSWORD are empty in phpunit.xml: no
        // hardcoded admin may appear.
        $this->assertDatabaseMissing('users', ['role' => 'super_admin']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function seeder_creates_admin_only_from_env_and_idempotently(): void
    {
        $previous = [
            'ADMIN_EMAIL' => $_SERVER['ADMIN_EMAIL'] ?? null,
            'ADMIN_PASSWORD' => $_SERVER['ADMIN_PASSWORD'] ?? null,
        ];

        try {
            foreach (['ADMIN_EMAIL' => 'boss@example.com', 'ADMIN_PASSWORD' => 'a-strong-password'] as $key => $value) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }

            $this->seed();
            $this->seed();

            $admins = User::where('email', 'boss@example.com')->get();
            $this->assertCount(1, $admins);
            $this->assertSame('super_admin', $admins->first()->role);
            $this->assertNotNull($admins->first()->email_verified_at);

            // The env password actually logs in.
            $this->postJson('/api/v1/auth/login', [
                'email' => 'boss@example.com',
                'password' => 'a-strong-password',
            ])->assertOk();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    putenv($key);
                    unset($_ENV[$key], $_SERVER[$key]);
                } else {
                    putenv("{$key}={$value}");
                    $_ENV[$key] = $value;
                    $_SERVER[$key] = $value;
                }
            }
        }
    }
}

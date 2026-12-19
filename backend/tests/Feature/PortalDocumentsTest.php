<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\Document;
use App\Models\ParentModel;
use App\Models\Session;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortalDocumentsTest extends TestCase
{
    private User $admin;
    private User $parentA;
    private User $parentB;
    private Student $childA;
    private Student $childB;
    private Application $applicationA;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');

        $this->admin = $this->makeUser('school_admin', 'admin@school.test');
        [$this->parentA, $this->childA] = $this->makeParentWithChild('parent-a@example.com', 'ADM-A1');
        [$this->parentB, $this->childB] = $this->makeParentWithChild('parent-b@example.com', 'ADM-B1');

        // Application linked to parent A only by applicant_email.
        $this->applicationA = Application::create([
            'applicant_name' => 'Parent A',
            'applicant_email' => 'Parent-A@Example.com',
            'applicant_phone' => '08012345678',
            'child_name' => 'Child A',
            'child_dob' => '2019-01-01',
            'child_gender' => 'female',
            'application_number' => 'APP-DOCS01',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_upload_for_own_child_is_stored_privately_with_random_name(): void
    {
        $response = $this->as($this->parentA)->post('/api/v1/parent/documents', [
            'student_id' => $this->childA->id,
            'title' => 'Birth certificate',
            'category' => 'birth_certificate',
            'file' => UploadedFile::fake()->create('birth certificate.pdf', 100, 'application/pdf'),
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.source', 'document');
        $response->assertJsonMissingPath('data.file_path');
        $this->assertStringNotContainsString('/storage/', $response->getContent());

        $document = Document::firstOrFail();
        $this->assertSame('birth certificate.pdf', $document->file_name);
        $this->assertStringStartsWith('documents/portal/', $document->file_path);
        $this->assertStringNotContainsString('birth', basename($document->file_path));
        Storage::disk('private')->assertExists($document->file_path);
        Storage::disk('public')->assertMissing($document->file_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_cannot_upload_for_another_child_or_application(): void
    {
        $this->as($this->parentA)->post('/api/v1/parent/documents', [
            'student_id' => $this->childB->id,
            'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertForbidden();

        $this->as($this->parentB)->post('/api/v1/parent/documents', [
            'application_id' => $this->applicationA->id,
            'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertForbidden();

        $this->assertSame(0, Document::count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_can_upload_for_own_application_matched_by_email(): void
    {
        $this->as($this->parentA)->post('/api/v1/parent/documents', [
            'application_id' => $this->applicationA->id,
            'category' => 'report_card',
            'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $this->assertDatabaseHas('documents', [
            'application_id' => $this->applicationA->id,
            'uploaded_by' => $this->parentA->id,
            'access_level' => 'private',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function download_is_owner_and_admin_only(): void
    {
        $document = $this->makeDocument($this->childA->id, null, $this->admin->id, 'secret-content');

        $owner = $this->as($this->parentA)
            ->get("/api/v1/parent/documents/{$document->id}/download");
        $owner->assertOk();
        $this->assertSame('secret-content', $owner->streamedContent());
        $owner->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString(
            'attachment',
            (string) $owner->headers->get('Content-Disposition')
        );

        // IDOR: another parent gets 404, anonymous 401, teacher 403.
        $this->as($this->parentB)
            ->get("/api/v1/parent/documents/{$document->id}/download")
            ->assertNotFound();
        $this->flushHeaders()->getJson("/api/v1/parent/documents/{$document->id}/download")
            ->assertUnauthorized();
        $teacher = $this->makeUser('teacher', 'teacher@school.test');
        $this->as($teacher)
            ->get("/api/v1/parent/documents/{$document->id}/download")
            ->assertForbidden();
        $this->as($teacher)
            ->get("/api/v1/admin/documents/{$document->id}/download")
            ->assertForbidden();

        $admin = $this->as($this->admin)
            ->get("/api/v1/admin/documents/{$document->id}/download");
        $admin->assertOk();
        $this->assertSame('secret-content', $admin->streamedContent());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parent_list_is_scoped_and_admin_list_sees_everything(): void
    {
        $mine = $this->makeDocument($this->childA->id, null, $this->admin->id);
        $theirs = $this->makeDocument($this->childB->id, null, $this->admin->id);
        $appDoc = $this->makeApplicationDocument($this->applicationA->id);
        $general = $this->makeDocument(null, null, $this->admin->id, 'handbook', 'parents');
        $staffOnly = $this->makeDocument(null, null, $this->admin->id, 'internal', 'private');

        $parentList = $this->as($this->parentA)->getJson('/api/v1/parent/documents?per_page=50');
        $parentList->assertOk();
        $keys = collect($parentList->json('data.data'))
            ->map(fn ($d) => $d['source'] . ':' . $d['id'])->all();
        $this->assertContains('document:' . $mine->id, $keys);
        $this->assertContains('application_document:' . $appDoc->id, $keys);
        $this->assertContains('document:' . $general->id, $keys);
        $this->assertNotContains('document:' . $theirs->id, $keys);
        $this->assertNotContains('document:' . $staffOnly->id, $keys);
        $this->assertStringNotContainsString('file_path', $parentList->getContent());
        $this->assertStringNotContainsString('/storage/', $parentList->getContent());

        $adminList = $this->as($this->admin)->getJson('/api/v1/admin/documents?per_page=50');
        $adminList->assertOk();
        $this->assertSame(5, $adminList->json('data.total'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_can_upload_for_any_student_and_general_parents_document(): void
    {
        $this->as($this->admin)->post('/api/v1/admin/documents', [
            'student_id' => $this->childB->id,
            'access_level' => 'parents', // must be forced private when linked
            'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('data.access_level', 'private');

        $general = $this->as($this->admin)->post('/api/v1/admin/documents', [
            'title' => 'Parent handbook',
            'access_level' => 'parents',
            'file' => UploadedFile::fake()->create('handbook.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        // Any parent may download the general parents document.
        $this->as($this->parentB)
            ->get('/api/v1/parent/documents/' . $general->json('data.id') . '/download')
            ->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admissions_upload_is_private_and_downloadable_only_by_owner_or_admin(): void
    {
        $response = $this->as($this->admin)->post(
            "/api/v1/admissions/applications/{$this->applicationA->id}/documents",
            [
                'document_type' => 'birth_certificate',
                'file' => UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf'),
            ]
        );

        $response->assertCreated();
        $response->assertJsonMissingPath('data.file_path');
        $this->assertStringNotContainsString('/storage/', $response->getContent());

        $document = ApplicationDocument::firstOrFail();
        $this->assertStringStartsWith('documents/applications/', $document->file_path);
        $this->assertStringNotContainsString('birth', basename($document->file_path));
        Storage::disk('private')->assertExists($document->file_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame($this->admin->id, $document->uploaded_by);

        // Admissions admin list also exposes no stored path.
        $list = $this->as($this->admin)
            ->getJson("/api/v1/admissions/applications/{$this->applicationA->id}/documents");
        $list->assertOk();
        $this->assertStringNotContainsString('file_path', $list->getContent());

        $this->as($this->parentA)
            ->get("/api/v1/parent/application-documents/{$document->id}/download")
            ->assertOk();
        $this->as($this->parentB)
            ->get("/api/v1/parent/application-documents/{$document->id}/download")
            ->assertNotFound();
        $this->flushHeaders()->getJson("/api/v1/parent/application-documents/{$document->id}/download")
            ->assertUnauthorized();
        $this->as($this->admin)
            ->get("/api/v1/admin/application-documents/{$document->id}/download")
            ->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function validation_rejects_bad_mime_and_oversize_files(): void
    {
        $this->as($this->parentA)->post('/api/v1/parent/documents', [
            'student_id' => $this->childA->id,
            'file' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');

        // A script renamed to .pdf is still rejected on sniffed mime.
        $this->as($this->parentA)->post('/api/v1/parent/documents', [
            'student_id' => $this->childA->id,
            'file' => UploadedFile::fake()->create('fake.pdf', 10, 'text/x-php'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->as($this->parentA)->post('/api/v1/parent/documents', [
            'student_id' => $this->childA->id,
            'file' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->as($this->admin)->post(
            "/api/v1/admissions/applications/{$this->applicationA->id}/documents",
            [
                'document_type' => 'birth_certificate',
                'file' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
            ]
        )->assertUnprocessable();

        $this->assertSame(0, Document::count());
        $this->assertSame(0, ApplicationDocument::count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function delete_cleans_up_the_private_file_and_respects_ownership(): void
    {
        $ownUpload = $this->makeDocument($this->childA->id, null, $this->parentA->id);
        $schoolIssued = $this->makeDocument($this->childA->id, null, $this->admin->id);
        $appDoc = $this->makeApplicationDocument($this->applicationA->id);

        // Parent cannot delete a school-issued document for their child.
        $this->as($this->parentA)
            ->deleteJson("/api/v1/parent/documents/{$schoolIssued->id}")
            ->assertNotFound();
        Storage::disk('private')->assertExists($schoolIssued->file_path);

        // Parent deletes their own upload; file is removed.
        $this->as($this->parentA)
            ->deleteJson("/api/v1/parent/documents/{$ownUpload->id}")
            ->assertOk();
        Storage::disk('private')->assertMissing($ownUpload->file_path);
        $this->assertDatabaseMissing('documents', ['id' => $ownUpload->id]);

        // Admin deletes the rest, including the admissions document.
        $this->as($this->admin)
            ->deleteJson("/api/v1/admin/documents/{$schoolIssued->id}")
            ->assertOk();
        Storage::disk('private')->assertMissing($schoolIssued->file_path);

        $this->as($this->admin)
            ->deleteJson("/api/v1/admin/application-documents/{$appDoc->id}")
            ->assertOk();
        Storage::disk('private')->assertMissing($appDoc->file_path);
        $this->assertDatabaseMissing('application_documents', ['id' => $appDoc->id]);
    }

    // ----- Helpers -------------------------------------------------------

    private function makeUser(string $role, string $email): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $email,
            'password' => Hash::make('password123'),
            'role' => $role,
            'email_verified_at' => now(),
        ]);
    }

    /** @return array{0: User, 1: Student} */
    private function makeParentWithChild(string $email, string $admissionNumber): array
    {
        $user = $this->makeUser('parent', $email);
        $profile = ParentModel::create(['user_id' => $user->id, 'phone' => '08012345678']);
        $child = Student::create([
            'admission_number' => $admissionNumber,
            'first_name' => 'Child',
            'last_name' => $admissionNumber,
            'date_of_birth' => '2018-01-01',
            'gender' => 'female',
            'parent_id' => $profile->id,
            'status' => 'active',
        ]);

        return [$user, $child];
    }

    private function makeDocument(
        ?int $studentId,
        ?int $applicationId,
        int $uploadedBy,
        string $contents = 'document-content',
        string $accessLevel = 'private'
    ): Document {
        $path = 'documents/portal/' . Str::uuid() . '.pdf';
        Storage::disk('private')->put($path, $contents);

        return Document::create([
            'title' => 'Document',
            'file_path' => $path,
            'file_name' => 'document.pdf',
            'file_size' => strlen($contents),
            'mime_type' => 'application/pdf',
            'category' => 'general',
            'student_id' => $studentId,
            'application_id' => $applicationId,
            'uploaded_by' => $uploadedBy,
            'uploaded_at' => now(),
            'access_level' => $accessLevel,
        ]);
    }

    private function makeApplicationDocument(int $applicationId): ApplicationDocument
    {
        $path = 'documents/applications/' . Str::uuid() . '.pdf';
        Storage::disk('private')->put($path, 'application-document-content');

        return ApplicationDocument::create([
            'application_id' => $applicationId,
            'document_type' => 'birth_certificate',
            'file_path' => $path,
            'file_name' => 'birth.pdf',
            'file_size' => 28,
            'mime_type' => 'application/pdf',
            'uploaded_by' => $this->admin->id,
            'uploaded_at' => now(),
            'verification_status' => 'pending',
        ]);
    }

    private function as(User $user): static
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

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ]);
    }
}

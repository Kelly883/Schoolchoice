<?php

namespace App\Features\Documents\Controllers;

use App\Features\Documents\Services\PrivateDocumentStorage;
use App\Features\Documents\Services\StorageQuota;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private documents: portal documents (documents table) and admissions
 * documents (application_documents table), presented as one list.
 *
 * Ownership rule:
 *  - Admin roles (super_admin, school_admin, admissions_officer, enforced
 *    by route middleware): every document.
 *  - A parent: documents linked to their own children
 *    (students.parent_id = their parent profile), documents linked to
 *    applications whose applicant_email matches their account email
 *    (applications have no user_id), documents they uploaded, and
 *    unlinked general documents an admin marked access_level=parents.
 *  - Anyone else: no route access; a parent asking for someone else's
 *    document gets 404 so existence is not leaked.
 *
 * Files live only on the private disk and are streamed by the download
 * endpoints after the ownership check. API responses never contain a
 * stored path or a public URL.
 */
class DocumentController extends Controller
{
    public function __construct(private PrivateDocumentStorage $storage)
    {
    }

    // ----- Admin ---------------------------------------------------------

    public function adminIndex(Request $request): JsonResponse
    {
        return $this->listResponse($request, null);
    }

    public function adminStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => PrivateDocumentStorage::fileRules(),
            'title' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:100',
            'student_id' => 'nullable|integer|exists:students,id',
            'application_id' => 'nullable|integer|exists:applications,id',
            'access_level' => 'nullable|in:private,parents',
        ]);

        if (!empty($validated['student_id']) && !empty($validated['application_id'])) {
            return $this->error('Link a document to a student or an application, not both.', 422);
        }

        $linked = !empty($validated['student_id']) || !empty($validated['application_id']);

        $document = $this->createDocument($request, $validated, [
            'student_id' => $validated['student_id'] ?? null,
            'application_id' => $validated['application_id'] ?? null,
            // A child's document is always private; 'parents' sharing is
            // only for unlinked general documents (e.g. a handbook).
            'access_level' => $linked ? 'private' : ($validated['access_level'] ?? 'private'),
        ]);

        app(\App\Features\Notifications\Services\NotificationService::class)
            ->documentUploaded($document);

        return response()->json([
            'success' => true,
            'message' => 'Document uploaded.',
            'data' => $this->presentDocument($document),
        ], 201);
    }

    public function adminDownload(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $document = Document::find($id);
        if (!$document) {
            return $this->error('Document not found.', 404);
        }

        return $this->stream($document->file_path, $document->file_name, $document->mime_type, $request->user()?->id, 'document', $document->id);
    }

    public function adminApplicationDocumentDownload(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $document = ApplicationDocument::find($id);
        if (!$document) {
            return $this->error('Document not found.', 404);
        }

        return $this->stream($document->file_path, $document->file_name, $document->mime_type, $request->user()?->id, 'application_document', $document->id);
    }

    public function adminDestroy(int $id): JsonResponse
    {
        $document = Document::find($id);
        if (!$document) {
            return $this->error('Document not found.', 404);
        }

        $this->storage->delete($document->file_path);
        $document->delete();

        return response()->json(['success' => true, 'message' => 'Document deleted.']);
    }

    public function adminApplicationDocumentDestroy(int $id): JsonResponse
    {
        $document = ApplicationDocument::find($id);
        if (!$document) {
            return $this->error('Document not found.', 404);
        }

        $this->storage->delete($document->file_path);
        $document->delete();

        return response()->json(['success' => true, 'message' => 'Document deleted.']);
    }

    // ----- Parent --------------------------------------------------------

    public function parentIndex(Request $request): JsonResponse
    {
        return $this->listResponse($request, $request->user());
    }

    public function parentStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => PrivateDocumentStorage::fileRules(),
            'title' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:100',
            'student_id' => 'nullable|integer|exists:students,id',
            'application_id' => 'nullable|integer|exists:applications,id',
        ]);

        $studentId = $validated['student_id'] ?? null;
        $applicationId = $validated['application_id'] ?? null;

        if ((bool) $studentId === (bool) $applicationId) {
            return $this->error('Choose one of your children or one of your applications for this document.', 422);
        }

        $user = $request->user();
        if ($studentId && !$this->childIds($user)->contains($studentId)) {
            return $this->error('You can only upload documents for your own children.', 403);
        }
        if ($applicationId && !$this->ownApplicationIds($user)->contains($applicationId)) {
            return $this->error('You can only upload documents for your own applications.', 403);
        }

        $document = $this->createDocument($request, $validated, [
            'student_id' => $studentId,
            'application_id' => $applicationId,
            'access_level' => 'private',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Document uploaded.',
            'data' => $this->presentDocument($document),
        ], 201);
    }

    public function parentDownload(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $document = Document::with(['student', 'application'])->find($id);
        if (!$document || !$this->parentCanAccess($request->user(), $document)) {
            return $this->error('Document not found.', 404);
        }

        return $this->stream($document->file_path, $document->file_name, $document->mime_type, $request->user()?->id, 'document', $document->id);
    }

    public function parentApplicationDocumentDownload(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $document = ApplicationDocument::with('application')->find($id);
        if (!$document
            || !$this->ownApplicationIds($request->user())->contains($document->application_id)) {
            return $this->error('Document not found.', 404);
        }

        return $this->stream($document->file_path, $document->file_name, $document->mime_type, $request->user()?->id, 'application_document', $document->id);
    }

    /**
     * A parent may delete only documents they uploaded themselves;
     * school-issued documents for their child are admin-managed.
     */
    public function parentDestroy(Request $request, int $id): JsonResponse
    {
        $document = Document::where('id', $id)
            ->where('uploaded_by', $request->user()->id)
            ->first();
        if (!$document) {
            return $this->error('Document not found.', 404);
        }

        $this->storage->delete($document->file_path);
        $document->delete();

        return response()->json(['success' => true, 'message' => 'Document deleted.']);
    }

    // ----- Internals -----------------------------------------------------

    private function createDocument(Request $request, array $validated, array $link): Document
    {
        StorageQuota::assertCanStore($request->user()?->id, (int) $request->file('file')->getSize());
        $stored = $this->storage->store($request->file('file'), 'documents/portal');

        $document = Document::create([
            'title' => $validated['title'] ?? $stored['file_name'],
            'file_path' => $stored['file_path'],
            'file_name' => $stored['file_name'],
            'file_size' => $stored['file_size'],
            'mime_type' => $stored['mime_type'],
            'category' => $validated['category'] ?? null,
            'student_id' => $link['student_id'],
            'application_id' => $link['application_id'],
            'uploaded_by' => $request->user()->id,
            'uploaded_at' => now(),
            'access_level' => $link['access_level'],
        ]);

        return $document->load(['student', 'application']);
    }

    /**
     * Unified, paginated list. $parent = null means admin (unscoped);
     * otherwise the list is restricted to that parent's documents.
     */
    private function listResponse(Request $request, ?User $parent): JsonResponse
    {
        $studentId = $request->filled('student_id') ? (int) $request->query('student_id') : null;
        $applicationId = $request->filled('application_id') ? (int) $request->query('application_id') : null;
        $category = $request->filled('category') ? (string) $request->query('category') : null;
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));

        // Paginate in SQL over a UNION of the two document sources
        // (ids + sort key only), then hydrate just the page. The old
        // implementation loaded every document into memory to slice it.
        $documents = Document::query()
            ->when($parent, fn ($q) => $this->scopeToParent($q, $parent))
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->when($applicationId, fn ($q) => $q->where('application_id', $applicationId))
            ->when($category, fn ($q) => $q->where('category', $category))
            ->selectRaw("'document' as source, id, COALESCE(uploaded_at, created_at) as sort_at");

        $applicationDocuments = ApplicationDocument::query()
            ->when($parent, fn ($q) => $q->whereIn('application_id', $this->ownApplicationIds($parent)))
            ->when($studentId, fn ($q) => $q->whereRaw('1 = 0'))
            ->when($applicationId, fn ($q) => $q->where('application_id', $applicationId))
            ->when($category, fn ($q) => $q->where('document_type', $category))
            ->selectRaw("'application_document' as source, id, COALESCE(uploaded_at, created_at) as sort_at");

        $union = $documents->unionAll($applicationDocuments);

        $total = \Illuminate\Support\Facades\DB::query()->fromSub(clone $union, 'docs')->count();
        $rows = \Illuminate\Support\Facades\DB::query()->fromSub($union, 'docs')
            ->orderByDesc('sort_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $docModels = Document::with(['student', 'application'])
            ->whereIn('id', $rows->where('source', 'document')->pluck('id'))
            ->get()->keyBy('id');
        $appDocModels = ApplicationDocument::with('application')
            ->whereIn('id', $rows->where('source', 'application_document')->pluck('id'))
            ->get()->keyBy('id');

        $data = $rows->map(function ($row) use ($docModels, $appDocModels, $parent) {
            if ($row->source === 'document') {
                $model = $docModels->get($row->id);

                return $model ? $this->presentDocument($model, $parent) : null;
            }
            $model = $appDocModels->get($row->id);

            return $model ? $this->presentApplicationDocument($model, $parent === null) : null;
        })->filter()->values();

        return response()->json([
            'success' => true,
            'data' => [
                'data' => $data,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ]);
    }

    private function scopeToParent($query, User $parent)
    {
        $childIds = $this->childIds($parent);
        $applicationIds = $this->ownApplicationIds($parent);

        return $query->where(function ($q) use ($parent, $childIds, $applicationIds) {
            $q->where('uploaded_by', $parent->id)
                ->orWhereIn('student_id', $childIds)
                ->orWhereIn('application_id', $applicationIds)
                ->orWhere(function ($general) {
                    $general->where('access_level', 'parents')
                        ->whereNull('student_id')
                        ->whereNull('application_id');
                });
        });
    }

    private function parentCanAccess(User $parent, Document $document): bool
    {
        if ($document->uploaded_by === $parent->id) {
            return true;
        }
        if ($document->student_id && $this->childIds($parent)->contains($document->student_id)) {
            return true;
        }
        if ($document->application_id
            && $this->ownApplicationIds($parent)->contains($document->application_id)) {
            return true;
        }

        return $document->access_level === 'parents'
            && !$document->student_id
            && !$document->application_id;
    }

    /** @return Collection<int, int> */
    private function childIds(User $parent): Collection
    {
        return $parent->parentProfile?->children()->pluck('id') ?? collect();
    }

    /**
     * Applications have no user_id; the link to a parent account is the
     * applicant email matching the account email (case-insensitive),
     * the same identity the public track endpoint relies on.
     *
     * @return Collection<int, int>
     */
    private function ownApplicationIds(User $parent): Collection
    {
        return Application::whereRaw('LOWER(applicant_email) = ?', [strtolower(trim($parent->email))])
            ->pluck('id');
    }

    private function stream(
        ?string $path,
        ?string $fileName,
        ?string $mimeType,
        ?int $actorId = null,
        ?string $source = null,
        ?int $documentId = null,
    ): StreamedResponse|JsonResponse {
        $disk = Storage::disk(PrivateDocumentStorage::DISK);
        if (!$path || !$disk->exists($path)) {
            return $this->error('Document file not found.', 404);
        }

        // Downloads of children's documents are audited (never blocks).
        try {
            \App\Models\AuditLog::create([
                'user_id' => $actorId,
                'action' => 'document.downloaded',
                'model_type' => $source === 'application_document'
                    ? ApplicationDocument::class
                    : Document::class,
                'model_id' => $documentId,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable) {
        }

        $safeName = PrivateDocumentStorage::safeOriginalName($fileName);

        return response()->streamDownload(function () use ($disk, $path) {
            $stream = $disk->readStream($path);
            if ($stream) {
                fpassthru($stream);
                fclose($stream);
            }
        }, $safeName, [
            'Content-Type' => $mimeType ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function presentDocument(Document $document, ?User $parent = null): array
    {
        return [
            'id' => $document->id,
            'source' => 'document',
            'title' => $document->title,
            'file_name' => $document->file_name,
            'file_size' => $document->file_size,
            'mime_type' => $document->mime_type,
            'category' => $document->category,
            'access_level' => $document->access_level,
            'student_id' => $document->student_id,
            'student' => $document->student ? [
                'id' => $document->student->id,
                'first_name' => $document->student->first_name,
                'last_name' => $document->student->last_name,
                'admission_number' => $document->student->admission_number,
            ] : null,
            'application_id' => $document->application_id,
            'application' => $document->application ? [
                'id' => $document->application->id,
                'application_number' => $document->application->application_number,
                'child_name' => $document->application->child_name,
            ] : null,
            'uploaded_by' => $document->uploaded_by,
            // Parents may delete only their own uploads (see parentDestroy).
            'can_delete' => $parent === null || $document->uploaded_by === $parent->id,
            'uploaded_at' => $document->uploaded_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
        ];
    }

    private function presentApplicationDocument(ApplicationDocument $document, bool $isAdmin = false): array
    {
        return [
            'id' => $document->id,
            'source' => 'application_document',
            'title' => $document->file_name,
            'file_name' => $document->file_name,
            'file_size' => $document->file_size,
            'mime_type' => $document->mime_type,
            'category' => $document->document_type,
            'access_level' => 'private',
            'student_id' => null,
            'student' => null,
            'application_id' => $document->application_id,
            'application' => $document->application ? [
                'id' => $document->application->id,
                'application_number' => $document->application->application_number,
                'child_name' => $document->application->child_name,
            ] : null,
            'uploaded_by' => $document->uploaded_by,
            'verification_status' => $document->verification_status,
            'can_delete' => $isAdmin,
            'uploaded_at' => $document->uploaded_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
        ];
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}

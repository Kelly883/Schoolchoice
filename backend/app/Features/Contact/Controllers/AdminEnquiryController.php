<?php

namespace App\Features\Contact\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Support\AuditsActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin inbox for public contact-form enquiries (contact_messages).
 * Roles (route-enforced): super_admin, school_admin,
 * admissions_officer. Status changes are audited.
 */
class AdminEnquiryController extends Controller
{
    use AuditsActions;

    public const STATUSES = ['new', 'read', 'replied', 'archived'];

    /**
     * GET admin/enquiries
     * Filters: ?status=new|read|replied|archived, ?search= (name,
     * email, phone, subject, message), ?date_from=, ?date_to=,
     * ?per_page= (1-100, default 20), ?page=
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
            'search' => 'nullable|string|max:255',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = ContactMessage::query()->latest();

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (!empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }
        if (!empty($validated['search'])) {
            $term = '%' . addcslashes(strtolower(trim($validated['search'])), '%_\\') . '%';
            $query->where(function ($q) use ($term) {
                foreach (['name', 'email', 'phone', 'subject', 'message'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '\\'", [$term]);
                }
            });
        }

        $paginator = $query->paginate($validated['per_page'] ?? 20);
        $paginator->getCollection()->transform(fn (ContactMessage $m) => $this->present($m));

        return response()->json([
            'success' => true,
            'data' => $paginator,
        ]);
    }

    /** GET admin/enquiries/{id} */
    public function show(int $id): JsonResponse
    {
        $enquiry = ContactMessage::find($id);
        if (!$enquiry) {
            return response()->json([
                'success' => false,
                'message' => 'Enquiry not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($enquiry),
        ]);
    }

    /**
     * PATCH admin/enquiries/{id} {status: new|read|replied|archived}
     * Audited as enquiry.status_changed (old/new status).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', self::STATUSES),
        ]);

        $enquiry = ContactMessage::find($id);
        if (!$enquiry) {
            return response()->json([
                'success' => false,
                'message' => 'Enquiry not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $old = $enquiry->status;
        if ($old !== $validated['status']) {
            $enquiry->update(['status' => $validated['status']]);
            $this->auditAction(
                $request,
                'enquiry.status_changed',
                $enquiry,
                ['status' => $old],
                ['status' => $validated['status']],
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Enquiry updated.',
            'data' => $this->present($enquiry->fresh()),
        ]);
    }

    private function present(ContactMessage $message): array
    {
        return [
            'id' => $message->id,
            'name' => $message->name,
            'email' => $message->email,
            'phone' => $message->phone,
            'subject' => $message->subject,
            'message' => $message->message,
            'status' => $message->status,
            'source' => 'contact_form',
            'ip_address' => $message->ip_address,
            'created_at' => $message->created_at?->toIso8601String(),
            'updated_at' => $message->updated_at?->toIso8601String(),
        ];
    }
}

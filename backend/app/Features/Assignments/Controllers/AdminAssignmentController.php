<?php

namespace App\Features\Assignments\Controllers;

use App\Features\Assignments\Services\AssignmentSupport;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Assignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin oversight (super_admin/school_admin), read-only. Available
 * even when the assignments module is toggled off, so existing
 * assignments/submissions stay inspectable.
 */
class AdminAssignmentController extends Controller
{
    /** GET admin/assignments (?class_id=&teacher_id=&status=&q=) */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => 'nullable|integer',
            'teacher_id' => 'nullable|integer',
            'status' => ['nullable', Rule::in(Assignment::STATUSES)],
            'q' => 'nullable|string|max:255',
            'search' => 'nullable|string|max:255',
        ]);
        $search = $validated['search'] ?? $validated['q'] ?? null;

        $query = Assignment::with(['schoolClass', 'subject', 'teacher.user'])
            ->withCount([
                'submissions',
                'submissions as graded_count' => fn ($q) => $q->whereNotNull('graded_at'),
            ])
            ->when($validated['class_id'] ?? null, fn ($q, $v) => $q->where('class_id', $v))
            ->when($validated['teacher_id'] ?? null, fn ($q, $v) => $q->where('teacher_id', $v))
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('due_at')->latest();
        if ($search !== null && trim($search) !== '') {
            $like = '%' . addcslashes(strtolower(trim($search)), '%_\\') . '%';
            $query->where(fn ($q) => $q
                ->whereRaw("LOWER(title) LIKE ? ESCAPE '\\'", [$like])
                ->orWhereRaw("LOWER(instructions) LIKE ? ESCAPE '\\'", [$like]));
        }
        $items = ListQuery::run($query, $request, 200,
            fn (Assignment $a) => AssignmentSupport::presentAssignment($a));

        return response()->json([
            'success' => true,
            'data' => $items,
            'assignments_enabled' => AssignmentSupport::enabled(),
        ]);
    }

    /** GET admin/assignments/{id} — with submissions summary + rows. */
    public function show(int $id): JsonResponse
    {
        $assignment = Assignment::with(['schoolClass', 'subject', 'teacher.user'])->find($id);
        if (!$assignment) {
            return response()->json([
                'success' => false,
                'message' => 'Assignment not found.',
            ], 404);
        }

        $data = AssignmentSupport::presentAssignment($assignment, null, true);
        $data['submissions'] = $assignment->submissions()->with('student')
            ->orderBy('submitted_at')->get()
            ->map(fn ($s) => AssignmentSupport::presentSubmission($s, true))
            ->values();

        return response()->json(['success' => true, 'data' => $data]);
    }
}

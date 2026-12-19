<?php

namespace App\Features\Assignments\Controllers;

use App\Features\Assignments\Services\AssignmentSupport;
use App\Http\Controllers\Controller;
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
        ]);

        $items = Assignment::with(['schoolClass', 'subject', 'teacher.user'])
            ->withCount([
                'submissions',
                'submissions as graded_count' => fn ($q) => $q->whereNotNull('graded_at'),
            ])
            ->when($validated['class_id'] ?? null, fn ($q, $v) => $q->where('class_id', $v))
            ->when($validated['teacher_id'] ?? null, fn ($q, $v) => $q->where('teacher_id', $v))
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['q'] ?? null, fn ($q, $v) => $q->where('title', 'like', '%' . $v . '%'))
            ->orderByDesc('due_at')->latest()
            ->limit(200)->get()
            ->map(fn (Assignment $a) => AssignmentSupport::presentAssignment($a))
            ->values();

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

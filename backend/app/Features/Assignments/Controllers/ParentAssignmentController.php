<?php

namespace App\Features\Assignments\Controllers;

use App\Features\Assignments\Services\AssignmentSupport;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Student;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Parent assignments (role:parent), read-only. Scoped through the
 * parent profile's children exactly like results/attendance: a
 * student_id that is not their child is a 404. Only published
 * assignments for the child's class, with that child's submission
 * and grade — never another child's.
 */
class ParentAssignmentController extends Controller
{
    /** GET parent/assignments (?student_id=) */
    public function index(Request $request): JsonResponse
    {
        if (!AssignmentSupport::enabled()) {
            return AssignmentSupport::disabledResponse();
        }

        $request->validate(['student_id' => 'nullable|integer']);
        $children = $this->children($request, $request->query('student_id'));
        if ($children instanceof JsonResponse) {
            return $children;
        }

        $rows = collect();
        foreach ($children as $child) {
            if (!$child->class_id) {
                continue;
            }
            $assignments = Assignment::with(['schoolClass', 'subject', 'teacher.user'])
                ->published()
                ->where('class_id', $child->class_id)
                ->orderByDesc('due_at')->latest()
                ->limit(200)->get();
            $mine = Submission::where('student_id', $child->id)
                ->whereIn('assignment_id', $assignments->pluck('id'))
                ->get()->keyBy('assignment_id');

            foreach ($assignments as $assignment) {
                $row = AssignmentSupport::presentAssignment(
                    $assignment,
                    $mine->get($assignment->id)
                );
                $row['student_id'] = $child->id;
                $row['student_name'] = trim($child->first_name . ' ' . $child->last_name);
                $rows->push($row);
            }
        }

        return response()->json(['success' => true, 'data' => $rows->values()]);
    }

    /** GET parent/assignments/{id} (?student_id=) */
    public function show(Request $request, int $id): JsonResponse
    {
        if (!AssignmentSupport::enabled()) {
            return AssignmentSupport::disabledResponse();
        }

        $request->validate(['student_id' => 'nullable|integer']);
        $children = $this->children($request, $request->query('student_id'));
        if ($children instanceof JsonResponse) {
            return $children;
        }

        $assignment = Assignment::with(['schoolClass', 'subject', 'teacher.user'])
            ->published()->find($id);
        $child = $assignment
            ? $children->firstWhere('class_id', $assignment->class_id)
            : null;
        if (!$assignment || !$child) {
            return response()->json([
                'success' => false,
                'message' => 'Assignment not found.',
            ], 404);
        }

        $submission = Submission::where('assignment_id', $assignment->id)
            ->where('student_id', $child->id)->first();

        $data = AssignmentSupport::presentAssignment($assignment, $submission);
        $data['student_id'] = $child->id;
        $data['student_name'] = trim($child->first_name . ' ' . $child->last_name);
        // Alias matching the roster shape parents already know.
        $data['submission'] = $data['my_submission'];

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** GET parent/assignments/{id}/attachment (?student_id=) */
    public function attachment(Request $request, int $id)
    {
        if (!AssignmentSupport::enabled()) {
            return AssignmentSupport::disabledResponse();
        }

        $request->validate(['student_id' => 'nullable|integer']);
        $children = $this->children($request, $request->query('student_id'));
        if ($children instanceof JsonResponse) {
            return $children;
        }

        $assignment = Assignment::published()->find($id);
        $child = $assignment
            ? $children->firstWhere('class_id', $assignment->class_id)
            : null;
        if (!$assignment || !$child || !$assignment->attachment_path) {
            return response()->json([
                'success' => false,
                'message' => 'Assignment not found.',
            ], 404);
        }

        return AssignmentSupport::streamFile(
            $assignment->attachment_path,
            $assignment->attachment_name
        );
    }

    /**
     * Own children, optionally narrowed to one. A foreign
     * student_id is a 404 (existence is never confirmed).
     *
     * @return \Illuminate\Support\Collection<int, Student>|JsonResponse
     */
    private function children(Request $request, mixed $studentId)
    {
        $children = $request->user()->parentProfile?->children()
            ->orderBy('first_name')->get() ?? collect();

        if ($studentId !== null && $studentId !== '') {
            $children = $children->where('id', (int) $studentId)->values();
            if ($children->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Child not found.',
                ], 404);
            }
        }

        return $children;
    }
}

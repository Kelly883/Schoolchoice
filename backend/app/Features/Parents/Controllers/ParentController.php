<?php

namespace App\Features\Parents\Controllers;

use App\Features\Payments\Services\PaymentPresenter;
use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Result;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ParentController extends Controller
{
    /**
     * The authenticated parent's own children.
     */
    public function children(Request $request): JsonResponse
    {
        $children = $request->user()->parentProfile?->children()
            ->with('class')
            ->orderBy('first_name')
            ->get() ?? collect();

        return response()->json([
            'success' => true,
            'data' => $children->map(fn (Student $s) => PaymentPresenter::student($s))->values(),
        ]);
    }

    /**
     * Detail for one of the authenticated parent's own children:
     * class, form teacher, academic session, attendance summary and
     * published-results count. A child that is not theirs (or does
     * not exist) is a 404 — existence is never confirmed.
     */
    public function child(Request $request, int $id): JsonResponse
    {
        $child = $request->user()->parentProfile?->children()
            ->with(['class.teacher.user', 'class.academicSession', 'academicSession'])
            ->find($id);

        if (!$child) {
            return response()->json([
                'success' => false,
                'message' => 'Child not found.',
            ], 404);
        }

        $counts = Attendance::where('student_id', $child->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $totalMarked = (int) $counts->sum();
        $attended = (int) ($counts['present'] ?? 0) + (int) ($counts['late'] ?? 0);

        $data = PeoplePresenter::student($child);
        $data['form_teacher'] = $child->class?->teacher ? [
            'id' => $child->class->teacher->id,
            'name' => $child->class->teacher->user?->name,
            'email' => $child->class->teacher->user?->email,
        ] : null;
        $data['academic_session'] = ($child->academicSession ?? $child->class?->academicSession)
            ? PeoplePresenter::academicSession($child->academicSession ?? $child->class->academicSession)
            : null;
        $data['attendance_summary'] = [
            'total_marked' => $totalMarked,
            'attendance_percentage' => $totalMarked > 0
                ? round(($attended / $totalMarked) * 100, 1) : null,
        ];
        $data['published_results_count'] = Result::where('student_id', $child->id)
            ->published()->count();

        return response()->json(['success' => true, 'data' => $data]);
    }
}

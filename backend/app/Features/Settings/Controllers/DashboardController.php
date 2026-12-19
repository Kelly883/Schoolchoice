<?php

namespace App\Features\Settings\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Attendance;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Result;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Real dashboard metrics computed from the database on every request.
 * Money is returned as decimal strings ("12500.00") like the payments API.
 */
class DashboardController extends Controller
{
    /**
     * GET admin/dashboard (super_admin, school_admin)
     */
    public function admin(): JsonResponse
    {
        $feesCollected = Payment::where('status', 'successful')->sum('amount');

        $outstanding = Invoice::whereIn('status', ['pending', 'partial'])
            ->sum(DB::raw('amount - COALESCE(paid_amount, 0)'));

        $today = now()->toDateString();
        $attendanceToday = Attendance::whereDate('date', $today)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $present = (int) ($attendanceToday['present'] ?? 0);
        $late = (int) ($attendanceToday['late'] ?? 0);
        $absent = (int) ($attendanceToday['absent'] ?? 0);
        $marked = (int) $attendanceToday->sum();

        return response()->json([
            'success' => true,
            'data' => [
                'total_students' => Student::count(),
                'active_students' => Student::where('status', 'active')->count(),
                'total_teachers' => Teacher::count(),
                'pending_applications' => Application::where('status', 'pending')->count(),
                'fees_collected' => $this->money($feesCollected),
                'outstanding_fees' => $this->money(max(0, (float) $outstanding)),
                'attendance_today' => [
                    'date' => $today,
                    'present' => $present,
                    'late' => $late,
                    'absent' => $absent,
                    'total_marked' => $marked,
                    // Null (not 0%) when nothing has been marked yet.
                    'percentage_present' => $marked > 0
                        ? round((($present + $late) / $marked) * 100, 1)
                        : null,
                ],
                'recent_applications' => Application::where('status', 'pending')
                    ->latest()
                    ->limit(5)
                    ->get(['id', 'child_name', 'applicant_name', 'status', 'application_number', 'created_at']),
            ],
        ]);
    }

    /**
     * GET parent/dashboard (parent) — scoped strictly to the caller's own
     * children via their parent profile.
     */
    public function parent(Request $request): JsonResponse
    {
        $parent = $request->user()->parentProfile;

        $children = $parent
            ? $parent->children()->with('class')->orderBy('first_name')->get()
            : collect();

        $childIds = $children->pluck('id');

        $outstanding = $childIds->isEmpty()
            ? 0
            : Invoice::whereIn('student_id', $childIds)
                ->whereIn('status', ['pending', 'partial'])
                ->sum(DB::raw('amount - COALESCE(paid_amount, 0)'));

        $unpaidInvoices = $childIds->isEmpty()
            ? 0
            : Invoice::whereIn('student_id', $childIds)
                ->whereIn('status', ['pending', 'partial'])
                ->count();

        // Read-only, audience-scoped like the parent announcements feed:
        // published, not expired, aimed at everyone, parents, or one of
        // the caller's children's classes.
        $childClassIds = $children->pluck('class_id')->filter()->unique();
        $announcements = Announcement::where('is_published', true)
            ->where(function ($query) use ($childClassIds) {
                $query->whereIn('audience', ['all', 'parents'])
                    ->orWhere(function ($q) use ($childClassIds) {
                        $q->where('audience', 'class')->whereIn('class_id', $childClassIds);
                    });
            })
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->limit(5)
            ->get(['id', 'title', 'content', 'audience', 'is_pinned', 'published_at']);

        // Only results the school has actually published (published_at set).
        $recentResults = $childIds->isEmpty()
            ? collect()
            : Result::with(['subject:id,name', 'student:id,first_name,last_name'])
                ->whereIn('student_id', $childIds)
                ->whereNotNull('published_at')
                ->orderByDesc('published_at')
                ->limit(5)
                ->get()
                ->map(fn (Result $result) => [
                    'id' => $result->id,
                    'student_id' => $result->student_id,
                    'student_name' => trim(($result->student->first_name ?? '') . ' ' . ($result->student->last_name ?? '')),
                    'subject_name' => $result->subject->name ?? null,
                    'score' => $result->score !== null ? (string) $result->score : null,
                    'grade' => $result->grade,
                    'published_at' => $result->published_at,
                ]);

        return response()->json([
            'success' => true,
            'data' => [
                'children_count' => $children->count(),
                'children' => $children->map(fn (Student $child) => [
                    'id' => $child->id,
                    'first_name' => $child->first_name,
                    'last_name' => $child->last_name,
                    'admission_number' => $child->admission_number,
                    'status' => $child->status,
                    'class_id' => $child->class_id,
                    'class_name' => $child->class
                        ? trim($child->class->name . ' ' . ($child->class->section ?? ''))
                        : null,
                ])->values(),
                'outstanding_balance' => $this->money(max(0, (float) $outstanding)),
                'unpaid_invoices_count' => $unpaidInvoices,
                'announcements' => $announcements,
                'recent_results' => $recentResults->values(),
            ],
        ]);
    }

    private function money(float|int|string|null $value): string
    {
        return number_format((float) ($value ?? 0), 2, '.', '');
    }
}

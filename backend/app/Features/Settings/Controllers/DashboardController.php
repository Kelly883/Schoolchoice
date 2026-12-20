<?php

namespace App\Features\Settings\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Attendance;
use App\Models\ContactMessage;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\SchoolTour;
use App\Models\Term;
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
        // Split: school fees (student invoices) vs application fees.
        $outstandingSchoolFees = Invoice::whereIn('status', ['pending', 'partial'])
            ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', 'application_fee'))
            ->sum(DB::raw('amount - COALESCE(paid_amount, 0)'));
        $outstandingApplicationFees = Invoice::whereIn('status', ['pending', 'partial'])
            ->where('kind', 'application_fee')
            ->sum(DB::raw('amount - COALESCE(paid_amount, 0)'));

        // Fees collected in the current term when a current term with
        // dates exists; otherwise a clearly-labelled trailing-30-days
        // figure (payments carry no term link of their own).
        $currentTerm = Term::where('is_current', true)->first();
        if ($currentTerm?->start_date && $currentTerm?->end_date) {
            $feesCollectedCurrentTerm = Payment::where('status', 'successful')
                ->whereBetween(DB::raw('COALESCE(paid_at, created_at)'), [
                    $currentTerm->start_date->startOfDay(),
                    $currentTerm->end_date->endOfDay(),
                ])
                ->sum('amount');
            $feesCollected30d = null;
        } else {
            $feesCollectedCurrentTerm = null;
            $feesCollected30d = Payment::where('status', 'successful')
                ->where(DB::raw('COALESCE(paid_at, created_at)'), '>=', now()->subDays(30))
                ->sum('amount');
        }

        // Admin inbox unread: messages addressed to any full admin
        // that are still unread (parent -> school threads route to an
        // admin recipient; that is the modelled admin inbox).
        $adminIds = \App\Models\User::whereIn('role', ['super_admin', 'school_admin'])->pluck('id');
        $unreadMessages = Message::whereIn('recipient_id', $adminIds)
            ->whereNull('read_at')
            ->count();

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
                'applications_in_queue' => Application::whereIn('status', [
                    'pending', 'under_review', 'exam_scheduled', 'interview_scheduled',
                ])->count(),
                'new_enquiries' => ContactMessage::where('status', 'new')->count(),
                'pending_tours' => SchoolTour::where('status', 'pending')->count(),
                'unread_messages' => $unreadMessages,
                'upcoming_events_count' => Event::where('event_date', '>=', now())->count(),
                'active_teachers' => Teacher::where('status', 'active')->count(),
                'fees_collected' => $this->money($feesCollected),
                // Exactly one of these two is non-null: current-term
                // when a dated current term exists, else trailing 30d.
                'fees_collected_current_term' => $feesCollectedCurrentTerm !== null
                    ? $this->money($feesCollectedCurrentTerm) : null,
                'fees_collected_30d' => $feesCollected30d !== null
                    ? $this->money($feesCollected30d) : null,
                'current_term' => $currentTerm ? [
                    'id' => $currentTerm->id,
                    'name' => $currentTerm->name,
                    'start_date' => $currentTerm->start_date?->toDateString(),
                    'end_date' => $currentTerm->end_date?->toDateString(),
                ] : null,
                'outstanding_fees' => $this->money(max(0, (float) $outstanding)),
                'outstanding_school_fees' => $this->money(max(0, (float) $outstandingSchoolFees)),
                'outstanding_application_fees' => $this->money(max(0, (float) $outstandingApplicationFees)),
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

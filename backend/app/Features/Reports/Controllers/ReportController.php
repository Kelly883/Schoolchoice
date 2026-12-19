<?php

namespace App\Features\Reports\Controllers;

use App\Features\Attendance\Controllers\AttendanceController;
use App\Features\Students\Controllers\StudentController;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Attendance;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin reports: real aggregates over the live tables, nothing
 * estimated. Money is summed in SQL and returned as 2dp strings
 * (decimal columns serialise as strings elsewhere in this API).
 *
 * RBAC (route-enforced): enrollment + admissions funnel for full
 * admins and admissions officers; fees for full admins and finance
 * officers; attendance for full admins only.
 *
 * Every report accepts ?format=csv for a CSV download of the same
 * numbers (same filters, same RBAC).
 */
class ReportController extends Controller
{
    /** Enrollment: totals by status, active by class and by gender. */
    public function enrollment(Request $request): JsonResponse|StreamedResponse
    {
        $request->validate([
            'academic_session_id' => 'nullable|integer|exists:academic_sessions,id',
            'format' => 'nullable|in:json,csv',
        ]);

        $base = Student::query()
            ->when($request->filled('academic_session_id'),
                fn ($q) => $q->where('academic_session_id', (int) $request->query('academic_session_id')));

        $byStatus = (clone $base)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $statuses = [];
        foreach (StudentController::STATUSES as $status) {
            $statuses[$status] = (int) ($byStatus[$status] ?? 0);
        }
        // Any legacy status outside the known list still counts.
        foreach ($byStatus as $status => $total) {
            if (!array_key_exists($status, $statuses)) {
                $statuses[$status] = (int) $total;
            }
        }

        $activeByClass = (clone $base)->where('status', 'active')
            ->whereNotNull('class_id')
            ->selectRaw('class_id, count(*) as total')
            ->groupBy('class_id')->pluck('total', 'class_id');
        $totalByClass = (clone $base)->whereNotNull('class_id')
            ->selectRaw('class_id, count(*) as total')
            ->groupBy('class_id')->pluck('total', 'class_id');

        $classes = SchoolClass::orderBy('name')->orderBy('section')->get()
            ->map(fn (SchoolClass $c) => [
                'class_id' => $c->id,
                'class_name' => trim($c->name . ' ' . ($c->section ?? '')),
                'active_students' => (int) ($activeByClass[$c->id] ?? 0),
                'total_students' => (int) ($totalByClass[$c->id] ?? 0),
            ])->values();

        $byGender = (clone $base)->where('status', 'active')
            ->selectRaw('gender, count(*) as total')
            ->groupBy('gender')->pluck('total', 'gender')
            ->map(fn ($t) => (int) $t);

        $data = [
            'total_students' => (int) array_sum($statuses),
            'active_students' => $statuses['active'] ?? 0,
            'unassigned_active_students' => (int) (clone $base)
                ->where('status', 'active')->whereNull('class_id')->count(),
            'by_status' => $statuses,
            'active_by_gender' => $byGender,
            'by_class' => $classes,
        ];

        if ($request->query('format') === 'csv') {
            return $this->csv('enrollment-report.csv',
                ['class', 'active_students', 'total_students'],
                $classes->map(fn ($c) => [$c['class_name'], $c['active_students'], $c['total_students']])->all());
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Fees: billed / collected / outstanding from invoices, overdue
     * subset, and successful-payment totals. ?from=&to= (dates) filter
     * invoices and payments by created_at.
     */
    public function fees(Request $request): JsonResponse|StreamedResponse
    {
        $this->validateRange($request);

        $invoices = Invoice::query();
        $this->applyRange($invoices, $request, 'created_at');

        $totals = (clone $invoices)->selectRaw(
            'count(*) as invoice_count,'
            . ' COALESCE(SUM(amount), 0) as billed,'
            . ' COALESCE(SUM(paid_amount), 0) as collected,'
            . ' COALESCE(SUM(CASE WHEN amount > paid_amount THEN amount - paid_amount ELSE 0 END), 0) as outstanding'
        )->first();

        $byStatus = (clone $invoices)
            ->selectRaw('status, count(*) as invoice_count,'
                . ' COALESCE(SUM(amount), 0) as billed,'
                . ' COALESCE(SUM(paid_amount), 0) as collected,'
                . ' COALESCE(SUM(CASE WHEN amount > paid_amount THEN amount - paid_amount ELSE 0 END), 0) as outstanding')
            ->groupBy('status')->get()
            ->map(fn ($row) => [
                'status' => $row->status,
                'invoice_count' => (int) $row->invoice_count,
                'billed' => $this->money($row->billed),
                'collected' => $this->money($row->collected),
                'outstanding' => $this->money($row->outstanding),
            ])->values();

        $overdue = (clone $invoices)
            ->where('status', '!=', 'paid')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', now()->toDateString())
            ->selectRaw('count(*) as invoice_count,'
                . ' COALESCE(SUM(CASE WHEN amount > paid_amount THEN amount - paid_amount ELSE 0 END), 0) as outstanding')
            ->first();

        $payments = Payment::where('status', 'successful');
        $this->applyRange($payments, $request, 'created_at');
        $paymentTotals = $payments->selectRaw(
            'count(*) as payment_count,'
            . ' COALESCE(SUM(amount), 0) as gross,'
            . ' COALESCE(SUM(refunded_amount), 0) as refunded'
        )->first();

        $data = [
            'invoice_count' => (int) $totals->invoice_count,
            'total_billed' => $this->money($totals->billed),
            'total_collected' => $this->money($totals->collected),
            'total_outstanding' => $this->money($totals->outstanding),
            'collection_rate_percent' => (float) $totals->billed > 0
                ? round(((float) $totals->collected / (float) $totals->billed) * 100, 1)
                : null,
            'by_status' => $byStatus,
            'overdue' => [
                'invoice_count' => (int) $overdue->invoice_count,
                'outstanding' => $this->money($overdue->outstanding),
            ],
            'successful_payments' => [
                'payment_count' => (int) $paymentTotals->payment_count,
                'gross' => $this->money($paymentTotals->gross),
                'refunded' => $this->money($paymentTotals->refunded),
                'net' => $this->money((float) $paymentTotals->gross - (float) $paymentTotals->refunded),
            ],
        ];

        if ($request->query('format') === 'csv') {
            $rows = $byStatus->map(fn ($r) => [
                $r['status'], $r['invoice_count'], $r['billed'], $r['collected'], $r['outstanding'],
            ])->all();
            $rows[] = ['TOTAL', $data['invoice_count'], $data['total_billed'],
                $data['total_collected'], $data['total_outstanding']];
            $rows[] = ['OVERDUE', $data['overdue']['invoice_count'], '', '', $data['overdue']['outstanding']];

            return $this->csv('fees-report.csv',
                ['invoice_status', 'invoice_count', 'billed', 'collected', 'outstanding'], $rows);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Attendance summary. ?term_id= and/or ?from=&to= on the attendance
     * date. Percentage counts present + late as attended (same rule as
     * the parent/teacher summaries).
     */
    public function attendance(Request $request): JsonResponse|StreamedResponse
    {
        $request->validate([
            'term_id' => 'nullable|integer|exists:terms,id',
            'format' => 'nullable|in:json,csv',
        ]);
        $this->validateRange($request);

        $base = Attendance::query()
            ->when($request->filled('term_id'),
                fn ($q) => $q->where('term_id', (int) $request->query('term_id')));
        $this->applyRange($base, $request, 'date');

        $counts = (clone $base)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $byStatus = [];
        foreach (AttendanceController::STATUSES as $status) {
            $byStatus[$status] = (int) ($counts[$status] ?? 0);
        }
        foreach ($counts as $status => $total) {
            if (!array_key_exists($status, $byStatus)) {
                $byStatus[$status] = (int) $total;
            }
        }
        $totalMarked = (int) array_sum($byStatus);
        $attended = ($byStatus['present'] ?? 0) + ($byStatus['late'] ?? 0);

        $classRows = (clone $base)
            ->selectRaw('class_id, status, count(*) as total')
            ->groupBy('class_id', 'status')->get();
        $classNames = SchoolClass::pluck('name', 'id');
        $classSections = SchoolClass::pluck('section', 'id');
        $byClass = [];
        foreach ($classRows as $row) {
            $key = $row->class_id ?? 0;
            $byClass[$key] ??= [
                'class_id' => $row->class_id,
                'class_name' => $row->class_id
                    ? trim(($classNames[$row->class_id] ?? 'Unknown class') . ' ' . ($classSections[$row->class_id] ?? ''))
                    : 'No class recorded',
                'total_marked' => 0,
                'attended' => 0,
            ];
            $byClass[$key]['total_marked'] += (int) $row->total;
            if (in_array($row->status, ['present', 'late'], true)) {
                $byClass[$key]['attended'] += (int) $row->total;
            }
        }
        $byClass = collect($byClass)->map(fn ($c) => [
            ...$c,
            'attendance_percentage' => $c['total_marked'] > 0
                ? round(($c['attended'] / $c['total_marked']) * 100, 1) : null,
        ])->sortBy('class_name')->values();

        $data = [
            'total_marked' => $totalMarked,
            'by_status' => $byStatus,
            'attendance_percentage' => $totalMarked > 0
                ? round(($attended / $totalMarked) * 100, 1) : null,
            'by_class' => $byClass,
        ];

        if ($request->query('format') === 'csv') {
            return $this->csv('attendance-report.csv',
                ['class', 'total_marked', 'attended_present_or_late', 'attendance_percentage'],
                $byClass->map(fn ($c) => [
                    $c['class_name'], $c['total_marked'], $c['attended'],
                    $c['attendance_percentage'] ?? '',
                ])->all());
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** Admissions funnel: counts per status, conversion, by desired class. */
    public function admissions(Request $request): JsonResponse|StreamedResponse
    {
        $this->validateRange($request);

        $base = Application::query();
        // submitted_at is the funnel entry; fall back to created_at for
        // any legacy row without it.
        if ($request->filled('from')) {
            $base->whereRaw('COALESCE(submitted_at, created_at) >= ?',
                [$request->query('from') . ' 00:00:00']);
        }
        if ($request->filled('to')) {
            $base->whereRaw('COALESCE(submitted_at, created_at) <= ?',
                [$request->query('to') . ' 23:59:59']);
        }

        $counts = (clone $base)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $funnel = [];
        foreach (Application::STATUSES as $status) {
            $funnel[$status] = (int) ($counts[$status] ?? 0);
        }
        foreach ($counts as $status => $total) {
            if (!array_key_exists($status, $funnel)) {
                $funnel[$status] = (int) $total;
            }
        }
        $total = (int) array_sum($funnel);

        $byClassCounts = (clone $base)
            ->selectRaw('desired_class_id, count(*) as total,'
                . ' SUM(CASE WHEN status = \'enrolled\' THEN 1 ELSE 0 END) as enrolled')
            ->groupBy('desired_class_id')->get();
        $classNames = SchoolClass::pluck('name', 'id');
        $classSections = SchoolClass::pluck('section', 'id');
        $byClass = $byClassCounts->map(fn ($row) => [
            'class_id' => $row->desired_class_id,
            'class_name' => $row->desired_class_id
                ? trim(($classNames[$row->desired_class_id] ?? 'Unknown class') . ' ' . ($classSections[$row->desired_class_id] ?? ''))
                : 'No class specified',
            'applications' => (int) $row->total,
            'enrolled' => (int) $row->enrolled,
        ])->sortByDesc('applications')->values();

        $data = [
            'total_applications' => $total,
            'funnel' => $funnel,
            'enrolled' => $funnel['enrolled'] ?? 0,
            'conversion_rate_percent' => $total > 0
                ? round((($funnel['enrolled'] ?? 0) / $total) * 100, 1) : null,
            'by_desired_class' => $byClass,
        ];

        if ($request->query('format') === 'csv') {
            $rows = collect($funnel)
                ->map(fn ($count, $status) => [$status, $count])->values()->all();
            $rows[] = ['TOTAL', $total];

            return $this->csv('admissions-report.csv', ['status', 'applications'], $rows);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    private function validateRange(Request $request): void
    {
        $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'format' => 'nullable|in:json,csv',
        ]);
    }

    private function applyRange($query, Request $request, string $column): void
    {
        if ($request->filled('from')) {
            $query->whereDate($column, '>=', $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate($column, '<=', $request->query('to'));
        }
    }

    private function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function csv(string $filename, array $headers, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}

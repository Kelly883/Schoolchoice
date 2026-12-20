<?php

namespace App\Features\Fees\Controllers;

use App\Support\AuditsActions;
use App\Features\Payments\Services\PaymentPresenter;
use App\Http\Controllers\Controller;
use App\Models\FeeStructure;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    use AuditsActions;

    /**
     * Admin invoice list (?status, ?student_id), paginated, with
     * student summary and outstanding balance.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Invoice::with(['student', 'feeStructure'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('student_id')) {
            $query->where('student_id', (int) $request->query('student_id'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Invoice $i) => PaymentPresenter::invoice($i));

        return response()->json([
            'success' => true,
            'data' => $paginator,
        ]);
    }

    /**
     * Create an invoice. Amount defaults to the fee structure amount when
     * one is given; an explicit amount overrides it. Without a fee
     * structure the amount is required.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|integer|exists:students,id',
            'fee_structure_id' => 'nullable|integer|exists:fee_structures,id',
            'amount' => 'nullable|numeric|gt:0|max:99999999.99|required_without:fee_structure_id',
            'due_date' => 'nullable|date',
            'description' => 'nullable|string|max:500',
        ]);

        $fee = isset($validated['fee_structure_id'])
            ? FeeStructure::find($validated['fee_structure_id'])
            : null;

        $invoice = Invoice::create([
            'student_id' => $validated['student_id'],
            'fee_structure_id' => $fee?->id,
            'kind' => 'school_fee',
            'description' => $validated['description'] ?? $fee?->name,
            'amount' => $validated['amount'] ?? $fee->amount,
            'due_date' => $validated['due_date'] ?? $fee?->due_date,
            // 'pending' is this schema's existing unpaid status value.
            'status' => 'pending',
            'generated_at' => now(),
            'paid_amount' => 0,
        ]);

        $this->auditAction($request, 'invoice.created', $invoice, null, [
            'student_id' => $invoice->student_id,
            'fee_structure_id' => $invoice->fee_structure_id,
            'amount' => (string) $invoice->amount,
            'due_date' => $invoice->due_date?->toDateString(),
        ]);
        app(\App\Features\Notifications\Services\NotificationService::class)
            ->invoiceIssued($invoice);
        $invoice->load(['student', 'feeStructure']);

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::invoice($invoice),
        ], 201);
    }

    /**
     * POST admin/invoices/bulk (super_admin, school_admin, finance_officer)
     * Issue one invoice per active student in a class for a fee
     * structure. Idempotent per student + fee structure: a student who
     * already has a (non-cancelled) invoice for the structure is
     * skipped and reported, never double-billed — re-running the same
     * bulk request creates nothing new. Without a fee structure,
     * amount + description are required and idempotency keys on
     * student + description + amount. term_id is accepted for
     * labelling/audit (invoices have no term column; the term name is
     * folded into the description when none is supplied).
     */
    public function bulkStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'fee_structure_id' => 'nullable|integer|exists:fee_structures,id',
            'term_id' => 'nullable|integer|exists:terms,id',
            'amount' => 'nullable|numeric|gt:0|max:99999999.99|required_without:fee_structure_id',
            'description' => 'nullable|string|max:500|required_without:fee_structure_id',
            'due_date' => 'nullable|date',
            // Preview only: report would-create/skipped, write nothing,
            // notify nobody, audit nothing (frontend preview-first UI).
            'dry_run' => 'sometimes|boolean',
            'preview' => 'sometimes|boolean',
        ]);

        $fee = isset($validated['fee_structure_id'])
            ? FeeStructure::find($validated['fee_structure_id'])
            : null;
        if ($fee?->class_id && (int) $fee->class_id !== (int) $validated['class_id']) {
            return response()->json([
                'success' => false,
                'message' => 'That fee structure belongs to a different class.',
            ], 422);
        }

        $term = isset($validated['term_id']) ? \App\Models\Term::find($validated['term_id']) : null;
        $amount = $validated['amount'] ?? $fee->amount;
        $description = $validated['description']
            ?? $fee?->name
            ?? 'School fees';
        if ($term && empty($validated['description'])) {
            $description .= ' — ' . $term->name;
        }
        $dueDate = $validated['due_date'] ?? $fee?->due_date;

        $students = \App\Models\Student::where('class_id', $validated['class_id'])
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        $dryRun = $request->boolean('dry_run') || $request->boolean('preview');
        $created = [];
        $skipped = [];
        \Illuminate\Support\Facades\DB::transaction(function () use (
            $students, $fee, $amount, $description, $dueDate, $dryRun, &$created, &$skipped
        ) {
            foreach ($students as $student) {
                $existing = Invoice::where('student_id', $student->id)
                    ->whereNotIn('status', ['cancelled', 'void', 'voided'])
                    ->when($fee,
                        fn ($q) => $q->where('fee_structure_id', $fee->id),
                        fn ($q) => $q->whereNull('fee_structure_id')
                            ->where('description', $description)
                            ->where('amount', number_format((float) $amount, 2, '.', '')))
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    $skipped[] = [
                        'student_id' => $student->id,
                        'invoice_id' => $existing->id,
                        'reason' => 'already_invoiced',
                    ];
                    continue;
                }
                if ($dryRun) {
                    $created[] = (object) [
                        'id' => null,
                        'student_id' => $student->id,
                        'amount' => $amount,
                    ];
                    continue;
                }
                $created[] = Invoice::create([
                    'student_id' => $student->id,
                    'fee_structure_id' => $fee?->id,
                    'kind' => 'school_fee',
                    'description' => $description,
                    'amount' => $amount,
                    'due_date' => $dueDate,
                    'status' => 'pending',
                    'generated_at' => now(),
                    'paid_amount' => 0,
                ]);
            }
        });

        foreach ($dryRun ? [] : $created as $invoice) {
            app(\App\Features\Notifications\Services\NotificationService::class)
                ->invoiceIssued($invoice);
        }

        $anchor = $fee ?? \App\Models\SchoolClass::find($validated['class_id']);
        if ($anchor && !$dryRun) {
            $this->auditAction($request, 'invoices.bulk_created', $anchor, null, [
                'class_id' => (int) $validated['class_id'],
                'fee_structure_id' => $fee?->id,
                'term_id' => $term?->id,
                'amount' => (string) $amount,
                'created_count' => count($created),
                'skipped_count' => count($skipped),
                'created_invoice_ids' => collect($created)->pluck('id')->all(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => ($dryRun ? 'Preview: would create ' : 'Created ') . count($created) . ' invoice(s), skipped '
                . count($skipped) . ' student(s) already invoiced.',
            'data' => [
                'class_id' => (int) $validated['class_id'],
                'fee_structure_id' => $fee?->id,
                'term_id' => $term?->id,
                'dry_run' => $dryRun,
                'created_count' => count($created),
                'would_create_count' => $dryRun ? count($created) : null,
                'total_amount' => number_format((float) $amount * count($created), 2, '.', ''),
                'skipped_count' => count($skipped),
                'created' => collect($created)->map(fn ($i) => [
                    'invoice_id' => $i->id,
                    'student_id' => $i->student_id,
                    'amount' => number_format((float) $i->amount, 2, '.', ''),
                ])->values(),
                'skipped' => $skipped,
            ],
        ], !$dryRun && $created !== [] ? 201 : 200);
    }

    public function show(int $id): JsonResponse
    {
        $invoice = Invoice::with(['student', 'feeStructure'])->find($id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::invoice($invoice),
        ]);
    }

    /**
     * Invoices for the authenticated parent's own children only.
     */
    public function parentIndex(Request $request): JsonResponse
    {
        $childIds = $request->user()->parentProfile?->children()->pluck('id') ?? collect();

        $invoices = Invoice::with(['student', 'feeStructure'])
            ->whereIn('student_id', $childIds)
            ->latest()
            ->get()
            ->map(fn (Invoice $i) => PaymentPresenter::invoice($i));

        return response()->json([
            'success' => true,
            'data' => $invoices,
        ]);
    }
}

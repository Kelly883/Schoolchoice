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
        ]);

        $fee = isset($validated['fee_structure_id'])
            ? FeeStructure::find($validated['fee_structure_id'])
            : null;

        $invoice = Invoice::create([
            'student_id' => $validated['student_id'],
            'fee_structure_id' => $fee?->id,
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
        $invoice->load(['student', 'feeStructure']);

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::invoice($invoice),
        ], 201);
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

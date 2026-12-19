<?php

namespace App\Features\Fees\Controllers;

use App\Support\AuditsActions;
use App\Features\Payments\Services\PaymentPresenter;
use App\Http\Controllers\Controller;
use App\Models\FeeStructure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeStructureController extends Controller
{
    use AuditsActions;

    /**
     * Public fee schedule for the admissions/fees page. Fee structures
     * have no draft state — every row is a live fee parents are invoiced
     * for — so all are listed, but only the fields a prospective parent
     * needs: no invoice counts or internal identifiers beyond the id.
     */
    public function publicIndex(): JsonResponse
    {
        $fees = FeeStructure::query()
            ->leftJoin('classes', 'classes.id', '=', 'fee_structures.class_id')
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'fee_structures.academic_session_id')
            ->orderBy('academic_sessions.name')
            ->orderBy('classes.name')
            ->orderBy('fee_structures.name')
            ->get([
                'fee_structures.*',
                'classes.name as class_name',
                'academic_sessions.name as academic_session_name',
            ])
            ->map(fn (FeeStructure $fee) => [
                'id' => $fee->id,
                'name' => $fee->name,
                'amount' => PaymentPresenter::money($fee->amount),
                'description' => $fee->description,
                'due_date' => $fee->due_date?->format('Y-m-d'),
                'is_recurring' => (bool) $fee->is_recurring,
                'class_name' => $fee->class_name,
                'academic_session_name' => $fee->academic_session_name,
            ]);

        return response()->json([
            'success' => true,
            'data' => $fees,
        ]);
    }

    public function index(): JsonResponse
    {
        $fees = FeeStructure::withCount('invoices')
            ->latest()
            ->get()
            ->map(fn (FeeStructure $f) => PaymentPresenter::feeStructure($f));

        return response()->json([
            'success' => true,
            'data' => $fees,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $fee = FeeStructure::create($validated);
        $this->auditAction($request, 'fee_structure.created', $fee, null, $validated);

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::feeStructure($fee),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $fee = FeeStructure::withCount('invoices')->find($id);

        if (!$fee) {
            return response()->json([
                'success' => false,
                'message' => 'Fee structure not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::feeStructure($fee),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $fee = FeeStructure::find($id);

        if (!$fee) {
            return response()->json([
                'success' => false,
                'message' => 'Fee structure not found.',
            ], 404);
        }

        $validated = $request->validate($this->rules(partial: true));
        $old = $fee->only(array_keys($validated));
        $fee->update($validated);
        $this->auditAction($request, 'fee_structure.updated', $fee, $old, $validated);

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::feeStructure($fee->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $fee = FeeStructure::find($id);

        if (!$fee) {
            return response()->json([
                'success' => false,
                'message' => 'Fee structure not found.',
            ], 404);
        }

        if ($fee->invoices()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This fee structure cannot be deleted because invoices reference it.',
            ], 422);
        }

        $snapshot = $fee->only(['name', 'amount', 'class_id']);
        $fee->delete();
        $this->auditAction(request(), 'fee_structure.deleted', $fee, $snapshot, null);

        return response()->json([
            'success' => true,
            'message' => 'Fee structure deleted.',
        ]);
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => "{$required}|string|max:255",
            'amount' => "{$required}|numeric|gt:0|max:99999999.99",
            'class_id' => 'nullable|integer|exists:classes,id',
            'academic_session_id' => 'nullable|integer|exists:academic_sessions,id',
            'due_date' => 'nullable|date',
            'description' => 'nullable|string|max:5000',
            'is_recurring' => 'nullable|boolean',
        ];
    }
}

<?php

namespace App\Features\Payments\Controllers;

use App\Features\Payments\Services\PaymentPresenter;
use App\Http\Controllers\Controller;
use App\Models\Receipt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    /**
     * The authenticated parent's own receipts, with payment reference
     * and invoice summary.
     */
    public function parentIndex(Request $request): JsonResponse
    {
        $receipts = Receipt::with('payment.invoice.student')
            ->whereHas('payment', fn ($q) => $q->where('user_id', $request->user()->id))
            ->latest()
            ->get()
            ->map(fn (Receipt $r) => PaymentPresenter::receipt($r));

        return response()->json([
            'success' => true,
            'data' => $receipts,
        ]);
    }

    /**
     * GET parent/receipts/{id} — printable receipt detail for a
     * receipt the parent paid, or that belongs to their own child's
     * invoice. Anyone else's receipt is a 404.
     */
    public function parentShow(Request $request, int $id): JsonResponse
    {
        $childIds = $request->user()->parentProfile?->children()->pluck('id') ?? collect();

        $receipt = Receipt::with('payment.invoice.student')
            ->whereKey($id)
            ->whereHas('payment', function ($q) use ($request, $childIds) {
                $q->where('user_id', $request->user()->id)
                    ->orWhereHas('invoice', fn ($invoice) => $invoice->whereIn('student_id', $childIds));
            })
            ->first();

        if (!$receipt) {
            return response()->json([
                'success' => false,
                'message' => 'Receipt not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $data = PaymentPresenter::receipt($receipt);
        $data['status'] = $receipt->isVoided() ? 'voided' : 'valid';
        $student = $receipt->payment?->invoice?->student;
        $data['currency'] = $receipt->payment?->currency;
        $data['payment_method'] = $receipt->payment?->gateway;
        $data['student_name'] = $student
            ? trim($student->first_name . ' ' . $student->last_name)
            : null;
        $data['description'] = $receipt->payment?->invoice?->description;
        $data['school_name'] = \App\Models\SchoolSetting::current()->school_name;

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * GET admin/receipts (super_admin, school_admin, finance_officer)
     * Read-only. Filters: ?status=valid|voided, ?search= (receipt
     * number, payment reference, student name/admission number,
     * payer name/email), ?date_from=, ?date_to= (issued date),
     * ?per_page= (1-100, default 20), ?page=
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|in:valid,voided',
            'search' => 'nullable|string|max:255',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = Receipt::with('payment.invoice.student', 'payment.user')
            ->latest('issued_at')
            ->latest('id');

        if (($validated['status'] ?? null) === 'valid') {
            $query->whereNull('voided_at');
        } elseif (($validated['status'] ?? null) === 'voided') {
            $query->whereNotNull('voided_at');
        }
        if (!empty($validated['date_from'])) {
            $query->whereDate('issued_at', '>=', $validated['date_from']);
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('issued_at', '<=', $validated['date_to']);
        }
        if (!empty($validated['search'])) {
            $term = '%' . addcslashes(strtolower(trim($validated['search'])), '%_\\') . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw("LOWER(receipt_number) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereHas('payment', function ($payment) use ($term) {
                        $payment->whereRaw("LOWER(gateway_reference) LIKE ? ESCAPE '\\'", [$term])
                            ->orWhereHas('user', fn ($user) => $user
                                ->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$term])
                                ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '\\'", [$term]))
                            ->orWhereHas('invoice.student', fn ($student) => $student
                                ->whereRaw("LOWER(first_name) LIKE ? ESCAPE '\\'", [$term])
                                ->orWhereRaw("LOWER(last_name) LIKE ? ESCAPE '\\'", [$term])
                                ->orWhereRaw("LOWER(admission_number) LIKE ? ESCAPE '\\'", [$term]));
                    });
            });
        }

        $paginator = $query->paginate($validated['per_page'] ?? 20);
        $paginator->getCollection()->transform(fn (Receipt $r) => $this->presentAdmin($r));

        return response()->json([
            'success' => true,
            'data' => $paginator,
        ]);
    }

    /** GET admin/receipts/{id} — read-only, same roles as the list. */
    public function adminShow(int $id): JsonResponse
    {
        $receipt = Receipt::with('payment.invoice.student', 'payment.user')->find($id);
        if (!$receipt) {
            return response()->json([
                'success' => false,
                'message' => 'Receipt not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->presentAdmin($receipt),
        ]);
    }

    /**
     * PaymentPresenter::receipt plus the admin-only extras: derived
     * status (valid|voided) and the payer identity.
     */
    private function presentAdmin(Receipt $receipt): array
    {
        $data = PaymentPresenter::receipt($receipt);
        $data['status'] = $receipt->isVoided() ? 'voided' : 'valid';

        $payer = $receipt->payment?->user;
        $data['payer'] = $payer ? [
            'id' => $payer->id,
            'name' => $payer->name,
            'email' => $payer->email,
        ] : null;

        // Flat conveniences for the admin register table.
        $student = $receipt->payment?->invoice?->student;
        $data['currency'] = $receipt->payment?->currency;
        $data['payment_method'] = $receipt->payment?->gateway;
        $data['payer_name'] = $payer?->name;
        $data['student_name'] = $student
            ? trim($student->first_name . ' ' . $student->last_name)
            : null;
        $data['description'] = $receipt->payment?->invoice?->description;

        return $data;
    }
}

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
}

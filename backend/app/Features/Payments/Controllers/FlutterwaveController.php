<?php

namespace App\Features\Payments\Controllers;

use App\Features\Payments\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FlutterwaveController extends GatewayController
{
    protected function gateway(): string
    {
        return 'flutterwave';
    }

    /**
     * Public webhook. Flutterwave v3 sends the dashboard-configured secret
     * hash verbatim in the `verif-hash` header (no body HMAC); it is
     * compared in constant time inside the service. Valid hash always
     * 200s; invalid/missing hash or secret fails closed 401.
     */
    public function webhook(Request $request, PaymentService $payments): JsonResponse
    {
        $status = $payments->handleFlutterwaveWebhook(
            $request->all(),
            $request->header('verif-hash'),
        );

        return response()->json([
            'success' => $status === 200,
            'message' => $status === 200 ? 'Webhook received.' : 'Invalid signature.',
        ], $status);
    }
}

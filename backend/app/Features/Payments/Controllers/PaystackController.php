<?php

namespace App\Features\Payments\Controllers;

use App\Features\Payments\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaystackController extends GatewayController
{
    protected function gateway(): string
    {
        return 'paystack';
    }

    /**
     * Public webhook. Signature = HMAC-SHA512(raw body, secret key),
     * verified in constant time inside the service. Valid signatures
     * always 200; invalid/missing signature or secret fails closed 401.
     */
    public function webhook(Request $request, PaymentService $payments): JsonResponse
    {
        $status = $payments->handlePaystackWebhook(
            $request->getContent(),
            $request->header('x-paystack-signature'),
        );

        return response()->json([
            'success' => $status === 200,
            'message' => $status === 200 ? 'Webhook received.' : 'Invalid signature.',
        ], $status);
    }
}

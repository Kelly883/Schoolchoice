<?php

return [
    // Payments are NGN only; currency is enforced server-side.
    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        // Paystack signs webhooks with HMAC-SHA512 over the raw body using
        // the secret key above. There is no separate webhook secret.
        'payment_url' => env('PAYSTACK_PAYMENT_URL', 'https://api.paystack.co'),
    ],
    'flutterwave' => [
        'public_key' => env('FLUTTERWAVE_PUBLIC_KEY'),
        'secret_key' => env('FLUTTERWAVE_SECRET_KEY'),
        // The secret hash configured in the Flutterwave dashboard webhook
        // settings. Flutterwave sends it verbatim in the `verif-hash`
        // header; it is compared in constant time, never used as an HMAC key.
        'webhook_secret_hash' => env('FLUTTERWAVE_WEBHOOK_SECRET_HASH'),
        'payment_url' => env('FLUTTERWAVE_PAYMENT_URL', 'https://api.flutterwave.com/v3'),
    ],
];

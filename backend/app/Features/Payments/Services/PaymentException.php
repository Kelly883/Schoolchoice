<?php

namespace App\Features\Payments\Services;

use RuntimeException;

/**
 * A payment-domain failure that maps directly onto an HTTP response.
 * Carries the payment row when one exists so the API can return its
 * truthful state alongside the error.
 */
class PaymentException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly mixed $payment = null,
    ) {
        parent::__construct($message);
    }
}

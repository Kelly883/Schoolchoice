<?php

namespace App\Features\Admissions\Services;

class AdmissionsException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 422)
    {
        parent::__construct($message);
    }
}

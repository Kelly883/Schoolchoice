<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests must never call a real external service (Paystack,
        // Flutterwave, ...). Fake the specific endpoints under test.
        Http::preventStrayRequests();

        $this->seed();
    }
}

<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Refund issuance gate
    |--------------------------------------------------------------------------
    |
    | Refunds are DISABLED by default. While disabled, no new money can
    | leave through the refund system: parent/admin refund creation,
    | approval, and retry (gateway issuance) are refused server-side.
    |
    | Truth recording is NOT gated: gateway webhooks, status refresh,
    | mismatch/reconciliation resolution, and read-only refund views keep
    | working so already-issued refunds and flagged records stay
    | reconcilable. System-created excess/overpayment refund requests
    | (records of money already owed back) are also still recorded; they
    | simply cannot be approved/issued while the gate is off.
    |
    | Set REFUNDS_ENABLED=true only after the enablement checklist in
    | DEPLOYMENT.md §7 is complete (adversarial re-probe pass + gateway
    | sandbox refund run). Anything other than a truthy boolean value
    | ("true", "1", "yes", "on") keeps refunds disabled.
    |
    */
    'enabled' => filter_var(env('REFUNDS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];

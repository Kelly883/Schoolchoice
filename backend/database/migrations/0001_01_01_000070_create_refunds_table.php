<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds: parent-requested, admin-approved gateway refunds.
 *
 * Money columns follow the payments/invoices convention: decimal(10,2)
 * naira, compared in integer kobo in code. Accounting is applied exactly
 * once when a refund reaches `processed` (see RefundService): the invoice
 * paid_amount is decremented, payments.refunded_amount is incremented,
 * and the receipt is voided on a full refund of its payment. The payment
 * row itself stays `successful` — a refund does not un-happen the charge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('NGN');
            $table->text('reason');
            // requested -> approved -> processing -> processed | failed
            // requested -> rejected. `processed`/`rejected` are terminal.
            $table->string('status')->default('requested');
            $table->string('gateway');
            // Gateway's own refund id (Paystack refund id / Flutterwave
            // refund id). Nullable until the gateway accepts the refund;
            // unique so one gateway refund maps to one local row.
            $table->string('gateway_refund_reference')->nullable()->unique();
            // Raw gateway payload: internal bookkeeping, never serialized.
            $table->json('gateway_response')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->text('failure_reason')->nullable();
            // Number of gateway refund attempts (approve + retries).
            $table->unsignedInteger('attempts')->default(0);
            // Client-supplied Idempotency-Key for refund requests, scoped
            // per requester by the composite unique index below.
            $table->string('idempotency_key')->nullable();
            $table->timestamps();

            $table->index(['payment_id', 'status']);
            $table->index('status');
            $table->index('requested_by');
            $table->unique(['requested_by', 'idempotency_key']);
        });

        Schema::table('payments', function (Blueprint $table) {
            // Total processed refunds against this payment. Tracked
            // separately from status: reconciliation semantics are
            // unchanged (`successful` stays terminal), refund state is
            // derived from this column in the presenter.
            $table->decimal('refunded_amount', 10, 2)->default(0);
        });

        Schema::table('receipts', function (Blueprint $table) {
            // Set when the receipt's payment is refunded in full. Partial
            // refunds leave the receipt valid and are surfaced as a note.
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn(['voided_at', 'void_reason']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('refunded_amount');
        });

        Schema::dropIfExists('refunds');
    }
};

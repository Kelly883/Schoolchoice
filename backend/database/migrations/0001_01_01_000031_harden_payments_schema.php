<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Client-supplied Idempotency-Key for initialize retries,
            // scoped per payer by the composite unique index below.
            $table->string('idempotency_key')->nullable();
        });

        Schema::table('payments', function (Blueprint $table) {
            // One gateway reference can only ever map to one payment row.
            // (Nullable: legacy rows without a reference stay valid; both
            // PostgreSQL and SQLite allow multiple NULLs in a unique index.)
            $table->unique('gateway_reference');
            $table->unique(['user_id', 'idempotency_key']);
        });

        Schema::table('receipts', function (Blueprint $table) {
            // Exactly one receipt per payment, enforced by the database.
            $table->unique('payment_id');
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropUnique(['payment_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'idempotency_key']);
            $table->dropUnique(['gateway_reference']);
            $table->dropColumn('idempotency_key');
        });
    }
};

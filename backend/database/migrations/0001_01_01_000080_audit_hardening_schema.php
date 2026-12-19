<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit hardening (P0/P1):
 *  - users.status (active|disabled) for account disablement.
 *  - Case-insensitive unique email: existing emails are normalized to
 *    lower-case, then a unique index on LOWER(email) is added.
 *    WARNING: if two existing accounts differ only by email case, the
 *    index creation will FAIL and this migration will stop. Resolve
 *    such duplicates manually (merge/disable one account) and re-run;
 *    do not drop the index to force it through.
 *  - payments.overpayment_amount / reconciliation_flag /
 *    previous_gateway_references: over-credit and orphaned-success
 *    flagging, plus idempotency-retry reference history so a superseded
 *    gateway reference stays resolvable.
 *  - payment_reconciliations: flagged records for signed success
 *    webhooks/verifies that match no (or a failed) payment.
 *  - refunds.gateway_amount / resolution: amount-mismatch parking and
 *    admin resolution bookkeeping.
 *  - failed_jobs + cache + cache_locks (database queue/cache drivers).
 *  - Indexes for FK lookups, attendance (class,date), dashboard sums
 *    and the message inbox.
 */
return new class extends Migration
{
    /** @var array<string, array<int, string>> table => columns */
    private array $indexes = [
        'sessions' => ['user_id', 'expires_at'],
        'parents' => ['user_id'],
        'teachers' => ['user_id'],
        'classes' => ['teacher_id', 'academic_session_id'],
        'subjects' => ['class_id', 'teacher_id'],
        'students' => ['class_id', 'parent_id', 'status'],
        'applications' => ['status', 'applicant_email'],
        'application_documents' => ['application_id'],
        'invoices' => ['student_id', 'status'],
        'payments' => ['invoice_id', 'status'],
        'attendance' => ['class_id', 'date'],
        'results' => ['student_id', 'term_id'],
        'messages' => ['thread_id', 'created_at'],
        'documents' => ['student_id', 'application_id', 'uploaded_by', 'access_level'],
        'audit_logs' => ['user_id', 'created_at'],
        'notifications' => ['user_id', 'read_at'],
        'terms' => ['academic_session_id', 'is_current'],
        'fee_structures' => ['class_id'],
        'timetable_entries' => ['teacher_id'],
        'refunds' => ['status', 'created_at'],
    ];

    private array $extraIndexes = [
        // [table, columns, name]
        ['payments', ['user_id', 'status'], 'payments_user_status_idx'],
        ['payments', ['status', 'paid_at'], 'payments_status_paid_idx'],
        ['attendance', ['student_id', 'date'], 'attendance_student_date_idx'],
        ['attendance', ['date', 'status'], 'attendance_date_status_idx'],
        ['messages', ['recipient_id', 'read_at'], 'messages_recipient_read_idx'],
        ['messages', ['parent_id'], 'messages_parent_idx'],
        ['announcements', ['is_published', 'published_at'], 'announcements_published_idx'],
        ['audit_logs', ['action', 'created_at'], 'audit_logs_action_created_idx'],
        ['users', ['role', 'status'], 'users_role_status_idx'],
        ['invoices', ['status', 'due_date'], 'invoices_status_due_idx'],
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('status')->default('active')->index();
        });

        // Normalize then enforce case-insensitive uniqueness.
        DB::statement('UPDATE users SET email = LOWER(TRIM(email))');
        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (LOWER(email))');

        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('overpayment_amount', 10, 2)->default(0);
            $table->string('reconciliation_flag')->nullable()->index();
            $table->json('previous_gateway_references')->nullable();
        });

        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->string('gateway');
            $table->string('gateway_reference');
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('currency', 3)->nullable();
            // flagged | resolved
            $table->string('status')->default('flagged')->index();
            $table->string('reason');
            $table->json('payload')->nullable();
            $table->timestamps();
            $table->unique(['gateway', 'gateway_reference', 'reason']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            // Actual amount the gateway reported refunding when it
            // differs from the requested amount (mismatch parking).
            $table->decimal('gateway_amount', 10, 2)->nullable();
            // Admin resolution of a parked mismatch:
            // accepted_gateway_amount | marked_failed_with_proof
            $table->string('resolution')->nullable();
        });

        if (!Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }

        if (!Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }

        if (!Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }

        foreach ($this->indexes as $tableName => $columns) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }
            $name = $tableName . '_' . implode('_', $columns) . '_idx';
            Schema::table($tableName, function (Blueprint $table) use ($columns, $name) {
                $table->index($columns, substr($name, 0, 63));
            });
        }

        foreach ($this->extraIndexes as [$tableName, $columns, $name]) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($columns, $name) {
                $table->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->extraIndexes as [$tableName, $columns, $name]) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($name));
            }
        }

        foreach ($this->indexes as $tableName => $columns) {
            if (Schema::hasTable($tableName)) {
                $name = substr($tableName . '_' . implode('_', $columns) . '_idx', 0, 63);
                Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($name));
            }
        }

        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
        Schema::dropIfExists('failed_jobs');

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['gateway_amount', 'resolution']);
        });

        Schema::dropIfExists('payment_reconciliations');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['reconciliation_flag']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['overpayment_amount', 'reconciliation_flag', 'previous_gateway_references']);
        });

        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};

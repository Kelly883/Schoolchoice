<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admissions completion (PRD Phase 7): application-fee payment,
 * entrance exam / interview scheduling, admission letters, enrollment
 * conversion, applicant communication, search/filter/export.
 *
 * Money linkage: an application fee is a normal invoice + payment so it
 * reconciles through the existing exactly-once PaymentService path.
 * That requires three columns to become nullable, because neither a
 * student nor a parent account exists before enrollment:
 *  - invoices.student_id   (application-fee invoices link via
 *                           invoices.application_id instead)
 *  - payments.user_id      (the payer is an unauthenticated applicant
 *                           authenticated by tracking credentials)
 *  - refunds.requested_by  (automatic overpayment/second-charge refund
 *                           requests for applicant payments have no
 *                           requesting user; admins still approve them
 *                           through the normal, gated refund flow)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_settings', function (Blueprint $table) {
            // Admin-configurable application fee. Disabled or zero means
            // no fee is required; the amount is snapshotted onto the
            // application's invoice at submission time.
            $table->boolean('application_fee_enabled')->default(false);
            $table->decimal('application_fee_amount', 10, 2)->default(0);
            // Admission-letter branding.
            $table->string('logo_url')->nullable();
            $table->string('brand_primary_color', 7)->nullable();
            $table->string('brand_secondary_color', 7)->nullable();
            $table->text('admission_letter_body')->nullable();
        });

        Schema::table('applications', function (Blueprint $table) {
            // SHA-256 hash of the tracking token handed to the applicant
            // once at submission; the plain token is never stored.
            $table->string('tracking_token_hash')->nullable();
            // Enrollment conversion anchors (idempotency): set once when
            // an approved application becomes a student record.
            $table->foreignId('enrolled_student_id')->nullable()
                ->constrained('students')->nullOnDelete();
            $table->timestamp('enrolled_at')->nullable();
            $table->foreignId('converted_by')->nullable()
                ->constrained('users')->nullOnDelete();
        });

        Schema::table('students', function (Blueprint $table) {
            // One student record per converted application, enforced by
            // the database so a retried/concurrent conversion cannot
            // duplicate the child.
            $table->foreignId('application_id')->nullable()->unique()
                ->constrained('applications')->nullOnDelete();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('application_id')->nullable()
                ->constrained('applications')->nullOnDelete();
            // school_fee (existing rows) | application_fee
            $table->string('kind')->default('school_fee');
            $table->string('description')->nullable();
            $table->index(['application_id', 'kind']);
        });

        // Nullable money columns (see header). ->change() keeps the
        // existing foreign keys; only the NOT NULL constraint drops.
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('student_id')->nullable()->change();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('requested_by')->nullable()->change();
        });

        Schema::create('admission_slots', function (Blueprint $table) {
            $table->id();
            // exam | interview
            $table->string('type');
            $table->string('title')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->string('venue');
            $table->unsignedInteger('capacity');
            // active | cancelled
            $table->string('status')->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['type', 'starts_at']);
        });

        Schema::create('application_schedule_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('applications')->cascadeOnDelete();
            $table->foreignId('slot_id')->constrained('admission_slots')->cascadeOnDelete();
            // assigned | completed | no_show | cancelled
            $table->string('status')->default('assigned');
            $table->foreignId('assigned_by')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            // Re-assigning to the same slot revives this row instead of
            // duplicating it (and double-counting capacity).
            $table->unique(['application_id', 'slot_id']);
            $table->index(['slot_id', 'status']);
        });

        Schema::create('application_communications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('applications')->cascadeOnDelete();
            $table->foreignId('sent_by')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->string('channel')->default('email');
            $table->string('recipient_email');
            $table->string('subject');
            $table->text('body');
            // status_change | custom | schedule | decision | null
            $table->string('template')->nullable();
            // queued (mail is dispatched via the queue) | failed
            $table->string('status')->default('queued');
            $table->timestamps();
            $table->index(['application_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_communications');
        Schema::dropIfExists('application_schedule_assignments');
        Schema::dropIfExists('admission_slots');

        // Restoring NOT NULL would fail if application-fee rows exist;
        // only do it when no such rows are present.
        if (!\Illuminate\Support\Facades\DB::table('refunds')->whereNull('requested_by')->exists()) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->foreignId('requested_by')->nullable(false)->change();
            });
        }
        if (!\Illuminate\Support\Facades\DB::table('payments')->whereNull('user_id')->exists()) {
            Schema::table('payments', function (Blueprint $table) {
                $table->foreignId('user_id')->nullable(false)->change();
            });
        }
        if (!\Illuminate\Support\Facades\DB::table('invoices')->whereNull('student_id')->exists()) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->foreignId('student_id')->nullable(false)->change();
            });
        }

        Schema::table('invoices', function (Blueprint $table) {
            // Index first: SQLite refuses to drop a column an index
            // still references (rollback failed there).
            $table->dropIndex(['application_id', 'kind']);
            $table->dropForeign(['application_id']);
            $table->dropColumn(['application_id', 'kind', 'description']);
        });
        Schema::table('students', function (Blueprint $table) {
            $table->dropForeign(['application_id']);
            $table->dropColumn('application_id');
        });
        Schema::table('applications', function (Blueprint $table) {
            $table->dropForeign(['enrolled_student_id']);
            $table->dropForeign(['converted_by']);
            $table->dropColumn(['tracking_token_hash', 'enrolled_student_id', 'enrolled_at', 'converted_by']);
        });
        Schema::table('school_settings', function (Blueprint $table) {
            $table->dropColumn([
                'application_fee_enabled', 'application_fee_amount',
                'logo_url', 'brand_primary_color', 'brand_secondary_color',
                'admission_letter_body',
            ]);
        });
    }
};

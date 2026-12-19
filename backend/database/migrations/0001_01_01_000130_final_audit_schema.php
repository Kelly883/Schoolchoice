<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Final-audit fixes:
 *  - applications: the apply form's desired class (by name, when no
 *    class row exists yet to reference), applicant address, current
 *    school and interested subject/programme are now stored instead
 *    of being collected and silently discarded.
 *  - school_settings: storage quotas enforced on authenticated
 *    uploads (per user and whole-school), admin-configurable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('desired_class_name')->nullable();
            $table->text('applicant_address')->nullable();
            $table->string('current_school')->nullable();
            $table->string('interested_subject')->nullable();
        });

        // File sizes so storage-quota accounting covers assignment
        // attachments/submissions too (documents already record it).
        Schema::table('assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('attachment_size')->nullable();
        });
        Schema::table('submissions', function (Blueprint $table) {
            $table->unsignedBigInteger('file_size')->nullable();
        });

        Schema::table('school_settings', function (Blueprint $table) {
            $table->unsignedInteger('storage_quota_mb_per_user')->default(200);
            $table->unsignedInteger('storage_quota_mb_school')->default(5120);
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn('file_size');
        });
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropColumn('attachment_size');
        });
        Schema::table('school_settings', function (Blueprint $table) {
            $table->dropColumn(['storage_quota_mb_per_user', 'storage_quota_mb_school']);
        });
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn([
                'desired_class_name', 'applicant_address',
                'current_school', 'interested_subject',
            ]);
        });
    }
};

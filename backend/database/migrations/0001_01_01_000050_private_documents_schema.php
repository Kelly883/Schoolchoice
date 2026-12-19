<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Portal documents can belong to a student or an application so
        // ownership (parent scoping) is enforceable; size/mime are kept
        // as metadata for safe download responses.
        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('applications')->nullOnDelete();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('mime_type')->nullable();
        });

        Schema::table('documents', function (Blueprint $table) {
            // Documents are private by default; the old 'public' default
            // must never apply to a child's file.
            $table->string('access_level')->default('private')->change();
        });

        // No production data exists yet, but never leave a row claiming
        // public access to a document.
        DB::table('documents')->where('access_level', 'public')
            ->update(['access_level' => 'private']);

        Schema::table('application_documents', function (Blueprint $table) {
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('application_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('uploaded_by');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->string('access_level')->default('public')->change();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('student_id');
            $table->dropConstrainedForeignId('application_id');
            $table->dropColumn(['file_size', 'mime_type']);
        });
    }
};

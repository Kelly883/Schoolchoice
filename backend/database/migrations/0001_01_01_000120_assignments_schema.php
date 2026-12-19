<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Assignments + submissions, and the school-wide assignments toggle.
 *
 * Settings are columns on the single school_settings row (see
 * SchoolSetting::current()), so the toggle is a boolean column
 * defaulting to enabled; existing rows are enabled by the default.
 * Assignment attachments and submission files live on the private
 * disk only — the *_path columns are never exposed by the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_settings', function (Blueprint $table) {
            $table->boolean('assignments_enabled')->default(true);
        });

        Schema::create('assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('instructions')->nullable();
            $table->dateTime('due_at');
            $table->decimal('max_score', 8, 2)->default(100);
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('status', 20)->default('draft'); // draft|published
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['class_id', 'status', 'due_at']);
            $table->index(['teacher_id', 'status']);
            $table->index('subject_id');
        });

        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->text('content')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->timestamp('submitted_at');
            $table->boolean('is_late')->default(false);
            $table->decimal('score', 8, 2)->nullable();
            $table->text('feedback')->nullable();
            $table->foreignId('graded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('graded_at')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'student_id']);
            $table->index('student_id');
            $table->index(['assignment_id', 'graded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submissions');
        Schema::dropIfExists('assignments');

        Schema::table('school_settings', function (Blueprint $table) {
            $table->dropColumn('assignments_enabled');
        });
    }
};

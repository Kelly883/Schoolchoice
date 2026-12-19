<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Results need an explicit maximum score so score validation
     * (0..max) and grade computation are server-side and consistent,
     * plus a uniqueness guarantee of one result per student/subject/term
     * so entry can upsert idempotently. Existing rows default to a
     * maximum of 100, matching how scores were previously interpreted.
     */
    public function up(): void
    {
        Schema::table('results', function (Blueprint $table) {
            $table->decimal('max_score', 6, 2)->default(100);
            $table->unique(['student_id', 'subject_id', 'term_id'], 'results_student_subject_term_unique');
        });
    }

    public function down(): void
    {
        Schema::table('results', function (Blueprint $table) {
            $table->dropUnique('results_student_subject_term_unique');
            $table->dropColumn('max_score');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teachers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->onDelete('set null');
            $table->string('phone')->nullable();
            $table->string('qualification')->nullable();
            // FK to subjects is added in 0001_01_01_000028: subjects references
            // teachers (teacher_id), so the two tables are circular and this
            // constraint cannot be declared at create time on PostgreSQL.
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->date('employment_date')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teachers');
    }
};

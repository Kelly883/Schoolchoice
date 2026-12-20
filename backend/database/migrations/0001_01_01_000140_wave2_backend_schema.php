<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backend wave 2:
 *  - applications.decided_at: when the admission decision was made
 *    (stamped on approve/reject/waitlist; the admission letter is
 *    dated with it instead of "today"). Backfilled from updated_at
 *    for applications already decided.
 *  - school_settings.tour_capacity_per_slot /
 *    admission_acceptance_deadline_days: per-school overrides for
 *    config/school.php (null = use the config/env default).
 *  - classes.capacity: optional class size cap enforced by class
 *    promotion (null = no cap configured).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('applications', 'decided_at')) {
            Schema::table('applications', function (Blueprint $table) {
                $table->timestamp('decided_at')->nullable();
            });
        }

        // Already-decided applications: best available decision date
        // is the last update (the status change touched the row).
        DB::table('applications')
            ->whereNull('decided_at')
            ->where(function ($q) {
                $q->whereNotNull('decision')
                    ->orWhereIn('status', ['approved', 'rejected', 'waitlisted', 'enrolled']);
            })
            ->update(['decided_at' => DB::raw('updated_at')]);

        Schema::table('school_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('school_settings', 'tour_capacity_per_slot')) {
                $table->unsignedInteger('tour_capacity_per_slot')->nullable();
            }
            if (!Schema::hasColumn('school_settings', 'admission_acceptance_deadline_days')) {
                $table->unsignedInteger('admission_acceptance_deadline_days')->nullable();
            }
        });

        if (!Schema::hasColumn('classes', 'capacity')) {
            Schema::table('classes', function (Blueprint $table) {
                $table->unsignedInteger('capacity')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('applications', 'decided_at')) {
            Schema::table('applications', function (Blueprint $table) {
                $table->dropColumn('decided_at');
            });
        }
        Schema::table('school_settings', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['tour_capacity_per_slot', 'admission_acceptance_deadline_days'],
                fn (string $c) => Schema::hasColumn('school_settings', $c),
            ));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
        if (Schema::hasColumn('classes', 'capacity')) {
            Schema::table('classes', function (Blueprint $table) {
                $table->dropColumn('capacity');
            });
        }
    }
};

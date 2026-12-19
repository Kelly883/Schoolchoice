<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retained identity evidence for gateway refund entries.
 *
 * A no-id / manual entry is identified by whatever evidence the
 * gateway happened to send (stable reference, merchant-note text,
 * gateway creation stamp). That evidence can appear, change format,
 * or disappear across replays, and the entry payload only ever held
 * the LATEST raw signal — so an adjusted entry could split into a
 * second full-amount entry on a replay whose evidence differed from
 * the last sighting. identity_evidence retains the union of every
 * evidence value ever seen for the entry; matching uses ANY retained
 * value. Idempotent (column guard), PostgreSQL + SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gateway_refund_entries')
            && !Schema::hasColumn('gateway_refund_entries', 'identity_evidence')) {
            Schema::table('gateway_refund_entries', function (Blueprint $table) {
                $table->json('identity_evidence')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('gateway_refund_entries')
            && Schema::hasColumn('gateway_refund_entries', 'identity_evidence')) {
            Schema::table('gateway_refund_entries', function (Blueprint $table) {
                $table->dropColumn('identity_evidence');
            });
        }
    }
};

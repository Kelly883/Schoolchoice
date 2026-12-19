<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Communications domain (announcements, messages, events/news/gallery):
 * - announcements gain class targeting (class_id, used when
 *   audience = 'class') and an explicit publish flag (published_at alone
 *   could not distinguish a draft from a scheduled announcement).
 * - messages gain thread_id: the root message id of the conversation
 *   (parent_id already pointed at the previous message).
 * - events gain an optional image and end date for the calendar.
 *
 * class_id / thread_id are plain indexed columns, not foreign keys:
 * adding a foreign key to an existing table is not portable to SQLite
 * (the test database), so referential checks live in validation
 * (exists:classes,id) and thread access is always resolved through the
 * root message in the controllers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->unsignedBigInteger('class_id')->nullable()->index();
            $table->boolean('is_published')->default(false);
        });

        // Anything that already had a publish date was live.
        DB::table('announcements')
            ->whereNotNull('published_at')
            ->update(['is_published' => true]);

        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('thread_id')->nullable()->index();
        });

        // Legacy replies belong to their parent message's thread.
        DB::table('messages')
            ->whereNotNull('parent_id')
            ->update(['thread_id' => DB::raw('parent_id')]);
        DB::table('messages')
            ->whereNull('parent_id')
            ->update(['thread_id' => DB::raw('id')]);

        Schema::table('events', function (Blueprint $table) {
            $table->string('image_path')->nullable();
            $table->dateTime('end_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['image_path', 'end_date']);
        });

        // SQLite refuses to drop an indexed column: drop indexes first.
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['thread_id']);
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('thread_id');
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex(['class_id']);
        });
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn(['class_id', 'is_published']);
        });
    }
};

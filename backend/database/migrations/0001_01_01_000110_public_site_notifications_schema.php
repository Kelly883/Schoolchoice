<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public-site completeness + notifications (PRD gap chunks 3+4):
 *  - testimonials (admin-managed, publish flag, sort order; nothing seeded)
 *  - school_settings.whatsapp_number + map coordinates (address already
 *    existed; the map embed/link are derived, no API key stored)
 *  - gallery video items (external YouTube/Vimeo embed URL, allowlisted
 *    in App\Features\Gallery\Services\VideoEmbed; image_url becomes
 *    nullable so a video item needs no poster image)
 *  - notifications category + dedupe_key (unique per user, so a repeated
 *    event — webhook replay, job retry, double publish — notifies once)
 *    + in_app_visible (an email-only delivery still records the dedupe
 *    row without showing in the in-app list)
 *  - notification_preferences (per user, per category, email/in-app)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('testimonials', function (Blueprint $table) {
            $table->id();
            $table->string('author_name');
            $table->string('author_role')->nullable();
            $table->text('quote');
            $table->boolean('is_published')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_published', 'sort_order']);
        });

        Schema::table('school_settings', function (Blueprint $table) {
            // International format, validated + normalised on write
            // (e.g. +2348012345678). Null = WhatsApp CTA hidden.
            $table->string('whatsapp_number', 20)->nullable();
            // Optional precise pin; when absent the map falls back to
            // the free-text address. Both-or-neither enforced on write.
            $table->decimal('map_latitude', 10, 7)->nullable();
            $table->decimal('map_longitude', 10, 7)->nullable();
        });

        Schema::table('gallery', function (Blueprint $table) {
            $table->string('media_type', 10)->default('image');
            $table->string('video_url', 2048)->nullable();
            $table->string('image_url')->nullable()->change();
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->string('category', 30)->nullable();
            $table->string('dedupe_key')->nullable();
            $table->boolean('in_app_visible')->default(true);
            // Null dedupe_keys never collide (Postgres/SQLite treat
            // NULLs as distinct), so ad-hoc notifications stay free-form.
            $table->unique(['user_id', 'dedupe_key']);
            $table->index(['user_id', 'read_at']);
        });

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 30);
            $table->boolean('email_enabled')->default(true);
            $table->boolean('in_app_enabled')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'dedupe_key']);
            $table->dropIndex(['user_id', 'read_at']);
            $table->dropColumn(['category', 'dedupe_key', 'in_app_visible']);
        });

        Schema::table('gallery', function (Blueprint $table) {
            $table->dropColumn(['media_type', 'video_url']);
            // image_url stays nullable on rollback: video rows may have
            // no image, and tightening would fail on real data.
        });

        Schema::table('school_settings', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_number', 'map_latitude', 'map_longitude']);
        });

        Schema::dropIfExists('testimonials');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor insights T1 (docs/prompts/visitor-insights.md): visitors who allowed personalisation, what they did, their
 * consent choices, and the admin settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insight_visitors', function (Blueprint $table) {
            $table->string('id', 26)->primary(); // ULID, also in the kh_vid cookie
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('consent_choice', 12)->default('all'); // all, essential (withdrawn)
            $table->unsignedSmallInteger('consent_version')->default(1);
            $table->string('referrer', 500)->nullable(); // first outside site, without its query
            $table->string('landing_path', 500)->nullable();
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('device', 10)->nullable(); // mobile, tablet, desktop
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
        });

        Schema::create('insight_events', function (Blueprint $table) {
            $table->id();
            $table->string('visitor_id', 26);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type', 30);
            $table->string('subject_type', 30)->nullable(); // product, listing, category, vertical
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('path', 500)->nullable();
            $table->string('search_query', 200)->nullable();
            $table->unsignedInteger('result_count')->nullable();
            $table->json('meta')->nullable(); // price, qty, order_id (a ULID), order total
            $table->timestamp('created_at')->nullable()->index();
            $table->index(['visitor_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('insight_consents', function (Blueprint $table) {
            $table->id();
            $table->string('visitor_id', 26)->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('choice', 12); // all, essential
            $table->unsignedSmallInteger('version');
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('insight_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('tracking_enabled')->default(false);
            $table->unsignedSmallInteger('retention_days')->default(180);
            $table->text('excluded_ips')->nullable(); // one per line
            $table->text('banner_text')->nullable();
            $table->unsignedSmallInteger('banner_version')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insight_settings');
        Schema::dropIfExists('insight_consents');
        Schema::dropIfExists('insight_events');
        Schema::dropIfExists('insight_visitors');
    }
};

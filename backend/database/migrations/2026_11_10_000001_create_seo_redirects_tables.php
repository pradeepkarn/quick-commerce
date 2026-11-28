<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redirects for old addresses, and a log of addresses that still end in 404 (docs/prompts/redirects.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_redirects', function (Blueprint $table) {
            $table->id();
            // Normalised: lowercase path without the host or trailing slash, then "?" and the sorted query, if any
            $table->string('source', 500)->unique();
            $table->string('target', 1000)->nullable(); // empty for 410 Gone
            $table->unsignedSmallInteger('status_code')->default(301);
            $table->boolean('is_active')->default(true);
            $table->string('origin', 20)->default('manual'); // manual, not_found_log, import, suggested
            $table->string('note', 300)->nullable();
            $table->unsignedInteger('hits')->default(0);
            $table->timestamp('last_hit_at')->nullable();
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->timestamps();
        });

        Schema::create('seo_not_found_logs', function (Blueprint $table) {
            $table->id();
            $table->string('path', 500)->unique();
            $table->unsignedInteger('hits')->default(0);
            $table->string('last_referrer', 500)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('resolved_at')->nullable(); // a redirect now covers it, or an admin ignored it
            $table->string('resolution', 20)->nullable(); // redirected, ignored
            $table->index(['resolved_at', 'hits']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_not_found_logs');
        Schema::dropIfExists('seo_redirects');
    }
};

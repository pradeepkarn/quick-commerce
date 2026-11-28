<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin-set SEO: per-page overrides and site-wide settings (docs/prompts/seo-admin.md). The SEO module owns both
     * tables, so catalogue edits and catalog imports never touch what an admin wrote.
     */
    public function up(): void
    {
        Schema::create('seo_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->string('subject_key', 100);
            $table->string('title', 120)->nullable();
            $table->string('description', 320)->nullable();
            $table->foreignId('og_media_id')->nullable()->constrained('content_media')->nullOnDelete();
            $table->boolean('noindex')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->unique(['subject_type', 'subject_key'], 'seo_overrides_subject_unique');
        });

        Schema::create('seo_settings', function (Blueprint $table) {
            $table->id();
            $table->text('default_description')->nullable();
            $table->foreignId('default_og_media_id')->nullable()->constrained('content_media')->nullOnDelete();
            $table->json('title_patterns')->nullable();
            $table->json('description_patterns')->nullable();
            $table->string('google_verification', 100)->nullable();
            $table->string('bing_verification', 100)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_settings');
        Schema::dropIfExists('seo_overrides');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Branding (name, logo, colours) and the CMS: pages, their versions, sections and media.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branding_settings', function (Blueprint $table) {
            $table->id();
            $table->string('marketplace_name')->default('Khilauna');
            $table->string('short_name')->nullable();
            $table->string('seller_area_name')->nullable();
            $table->string('admin_area_name')->nullable();
            $table->string('support_email')->nullable();
            $table->string('default_logo_light')->nullable();
            $table->string('default_logo_dark')->nullable();
            $table->string('storefront_logo_light')->nullable();
            $table->string('storefront_logo_dark')->nullable();
            $table->string('customer_logo_light')->nullable();
            $table->string('customer_logo_dark')->nullable();
            $table->string('seller_logo_light')->nullable();
            $table->string('seller_logo_dark')->nullable();
            $table->string('admin_logo_light')->nullable();
            $table->string('admin_logo_dark')->nullable();
            $table->string('email_logo_light')->nullable();
            $table->string('email_logo_dark')->nullable();
            $table->string('favicon')->nullable();
            $table->timestamps();
        });

        Schema::create('content_media', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->string('disk', 50)->default('public');
            $table->string('path', 500);
            $table->json('variants')->nullable();
            $table->string('mime_type', 100)->index();
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('alt_text');
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('content_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 150)->unique();
            $table->string('title');
            $table->string('type', 30)->default('landing');
            $table->string('status', 30)->default('draft');
            $table->string('seo_title')->nullable();
            $table->text('seo_description')->nullable();
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->timestamp('scheduled_publish_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'scheduled_publish_at']);
            $table->index(['type', 'status']);
        });

        Schema::create('content_page_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('page_id')->constrained('content_pages')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->json('snapshot');
            $table->foreignId('published_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->unique(['page_id', 'version_number']);
        });

        Schema::create('content_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('page_id')->constrained('content_pages')->cascadeOnDelete();
            $table->string('type', 50);
            $table->unsignedInteger('schema_version')->default(1);
            $table->unsignedInteger('position')->default(0);
            $table->string('visibility', 20)->default('all');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_hidden')->default(false);
            $table->json('settings');
            $table->timestamps();
            $table->index(['page_id', 'is_hidden']);
            $table->index(['page_id', 'position']);
        });

        Schema::create('content_section_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained('content_sections')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('desktop_media_id')->nullable()->constrained('content_media')->restrictOnDelete();
            $table->foreignId('mobile_media_id')->nullable()->constrained('content_media')->restrictOnDelete();
            $table->string('link_type', 30)->nullable();
            $table->string('link_id', 150)->nullable();
            $table->string('link_url', 1000)->nullable();
            $table->json('settings');
            $table->timestamps();
            $table->index(['section_id', 'position']);
        });

        Schema::table('content_pages', function (Blueprint $table) {
            $table->foreign('published_version_id')->references('id')->on('content_page_versions')->nullOnDelete();
        });

        // The shop starts with the app's name; admins change it in Admin -> Branding
        $name = (string) config('app.name');
        DB::table('branding_settings')->insert([
            'marketplace_name' => $name,
            'short_name' => $name,
            'seller_area_name' => "{$name} Seller Center",
            'admin_area_name' => "{$name} Admin Panel",
            'support_email' => 'support@'.strtolower(str_replace([' ', '.'], '', $name)).'.com',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('content_pages', function (Blueprint $table) {
            $table->dropForeign('content_pages_published_version_id_foreign');
        });
        Schema::dropIfExists('content_section_items');
        Schema::dropIfExists('content_sections');
        Schema::dropIfExists('content_page_versions');
        Schema::dropIfExists('content_pages');
        Schema::dropIfExists('content_media');
        Schema::dropIfExists('branding_settings');
    }
};

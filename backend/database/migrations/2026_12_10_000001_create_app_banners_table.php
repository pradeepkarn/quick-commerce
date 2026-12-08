<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_banners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('content_media_id')->constrained('content_media')->restrictOnDelete();
            $table->string('alt_text', 160);
            $table->string('link_type', 20);
            $table->string('link_value', 500);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'sort_order'], 'app_banners_live_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_banners');
    }
};

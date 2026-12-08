<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Something wrong?" reports from stores about shared catalogue details (docs/prompts/catalogue-templates.md, T5). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('field', 20);
            $table->string('message', 300);
            $table->string('status', 20)->default('open');
            $table->string('admin_note', 300)->nullable();
            $table->foreignId('resolved_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index(['seller_profile_id', 'id']);
            $table->index(['product_id', 'seller_profile_id', 'field', 'status'], 'catalogue_reports_open_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_reports');
    }
};

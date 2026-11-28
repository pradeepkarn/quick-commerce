<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product videos V2 (docs/prompts/product-videos.md): admin reviews each video before customers see it. Videos
 * already uploaded start as waiting for review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_videos', function (Blueprint $table) {
            $table->string('review_status', 20)->default('pending')->after('status');
            $table->string('review_reason', 500)->nullable()->after('review_status');
            $table->timestamp('reviewed_at')->nullable()->after('review_reason');
            $table->foreignId('reviewed_by_admin_id')->nullable()->after('reviewed_at')->constrained('admins')->nullOnDelete();

            $table->index(['product_id', 'review_status']);
        });
    }

    public function down(): void
    {
        Schema::table('product_videos', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'review_status']);
            $table->dropConstrainedForeignId('reviewed_by_admin_id');
            $table->dropColumn(['review_status', 'review_reason', 'reviewed_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Likes, shares and comments on reels (docs/prompts/product-videos.md, V3b). Each belongs to a product video and goes
 * with it when the video is removed or replaced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_video_id')->constrained('product_videos')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            // A random token kept in the guest's session (no cookie consent needed); null once signed in
            $table->string('guest_token', 64)->nullable();
            $table->timestamps();

            $table->unique(['product_video_id', 'user_id']);
            $table->unique(['product_video_id', 'guest_token']);
            $table->index('guest_token');
        });

        Schema::create('video_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_video_id')->constrained('product_videos')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('medium', 20);
            $table->timestamp('created_at')->nullable();

            $table->index(['product_video_id', 'medium']);
        });

        Schema::create('video_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_video_id')->constrained('product_videos')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('body', 300);
            $table->string('status', 20)->default('pending');
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->index(['product_video_id', 'status']);
            $table->index(['user_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_comments');
        Schema::dropIfExists('video_shares');
        Schema::dropIfExists('video_likes');
    }
};

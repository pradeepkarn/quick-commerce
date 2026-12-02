<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product reviews and the summary shown on each product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('reviewable_type', 64)->default('product');
            $table->unsignedBigInteger('reviewable_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 120);
            $table->unsignedTinyInteger('rating');
            $table->string('title', 120)->nullable();
            $table->text('comment');
            $table->boolean('is_verified_purchase')->default(true);
            $table->string('status', 20)->default('approved');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('order_item_id', 64)->nullable()->index();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->timestamps();
            $table->index(['reviewable_type', 'reviewable_id', 'status', 'created_at'], 'product_reviews_reviewable_status_created_index');
            $table->index(['user_id', 'created_at']);
            $table->unique(['reviewable_type', 'reviewable_id', 'user_id'], 'uq_user_product_review');
        });

        Schema::create('review_summaries', function (Blueprint $table) {
            $table->id();
            $table->string('reviewable_type', 64);
            $table->unsignedBigInteger('reviewable_id');
            $table->decimal('rating_avg', 3, 2)->default(0.00);
            $table->unsignedInteger('rating_count')->default(0);
            $table->unsignedInteger('star_1')->default(0);
            $table->unsignedInteger('star_2')->default(0);
            $table->unsignedInteger('star_3')->default(0);
            $table->unsignedInteger('star_4')->default(0);
            $table->unsignedInteger('star_5')->default(0);
            $table->timestamp('updated_at')->useCurrent();
            $table->index(['reviewable_type', 'rating_avg']);
            $table->unique(['reviewable_type', 'reviewable_id'], 'uq_review_summaries');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_summaries');
        Schema::dropIfExists('product_reviews');
    }
};

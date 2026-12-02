<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coupons, where they apply, and each use on an order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('discount_type', 20);
            $table->unsignedBigInteger('discount_value');
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->unsignedBigInteger('min_order_amount')->default(0);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->unsignedInteger('usage_limit_total')->nullable();
            $table->unsignedInteger('usage_limit_per_user')->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->boolean('first_order_only')->default(false);
            $table->boolean('featured')->default(false);
            $table->string('promo_text', 140)->nullable();
            $table->string('funded_by', 20)->default('platform');
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at', 'expires_at']);
        });

        Schema::create('coupon_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons')->cascadeOnDelete();
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id');
            $table->string('rule_type', 10);
            $table->timestamps();
            $table->index(['scope_type', 'scope_id']);
            $table->unique(['coupon_id', 'scope_type', 'scope_id'], 'uq_coupon_scope');
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons')->restrictOnDelete();
            $table->string('coupon_code', 32);
            $table->string('customer_reference', 64)->index();
            $table->string('order_reference', 64)->index();
            $table->string('idempotency_key', 64)->unique();
            $table->unsignedBigInteger('discount_amount');
            $table->json('line_allocations');
            $table->string('funded_by', 20)->default('platform');
            $table->string('status', 20)->default('redeemed');
            $table->unsignedBigInteger('released_amount')->default(0);
            $table->dateTime('redeemed_at');
            $table->dateTime('released_at')->nullable();
            $table->timestamps();
            $table->index(['coupon_id', 'customer_reference', 'status']);
            $table->index(['coupon_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupon_scopes');
        Schema::dropIfExists('coupons');
    }
};

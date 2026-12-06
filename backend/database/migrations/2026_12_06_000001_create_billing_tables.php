<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chunk 6: merchant plans and subscriptions (docs/prompts/saas-billing.md). Everything here is edited in admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('monthly_price_paise');
            $table->unsignedInteger('commission_bps')->nullable();
            $table->unsignedInteger('max_stores')->nullable();
            $table->unsignedInteger('max_listings_per_store')->nullable();
            $table->unsignedInteger('max_staff')->nullable();
            $table->unsignedInteger('max_riders')->nullable();
            $table->boolean('is_public')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('razorpay_plan_id_test')->nullable();
            $table->string('razorpay_plan_id_live')->nullable();
            $table->timestamps();
        });

        Schema::create('billing_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('auto_trial')->default(true);
            $table->foreignId('trial_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->unsignedSmallInteger('trial_days')->default(30);
            $table->unsignedSmallInteger('grace_days')->default(7);
            $table->timestamps();
        });

        Schema::create('merchant_subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('merchant_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->json('plan_snapshot');
            $table->string('status', 20)->index();
            $table->string('billing', 20);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->string('razorpay_subscription_id')->nullable()->unique();
            $table->string('razorpay_mode', 10)->nullable();
            // Set when the row is replaced or ends for good; the current row has none
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['merchant_id', 'ended_at']);
        });

        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreignUlid('merchant_subscription_id')->nullable()->constrained('merchant_subscriptions')->nullOnDelete();
            $table->string('type', 60);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['merchant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('merchant_subscriptions');
        Schema::dropIfExists('billing_settings');
        Schema::dropIfExists('plans');
    }
};

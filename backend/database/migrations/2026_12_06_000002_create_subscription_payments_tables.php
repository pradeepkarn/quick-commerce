<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chunk 6, Phase 2: Razorpay Subscriptions checkouts and the GST invoice for every charge (docs/prompts/saas-billing.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // A Razorpay subscription made for a merchant who is about to approve the mandate in Checkout
        Schema::create('subscription_checkouts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('merchant_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('razorpay_subscription_id')->unique();
            $table->string('razorpay_mode', 10);
            $table->timestamp('starts_at')->nullable();
            $table->string('status', 20)->default('created');
            $table->timestamp('authenticated_at')->nullable();
            $table->timestamps();
            $table->index(['merchant_id', 'status']);
        });

        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('merchant_subscription_id')->nullable()->constrained('merchant_subscriptions')->nullOnDelete();
            $table->foreignId('merchant_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->string('number', 30)->unique();
            $table->string('plan_name', 80);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->unsignedBigInteger('taxable_paise');
            $table->unsignedBigInteger('cgst_paise')->default(0);
            $table->unsignedBigInteger('sgst_paise')->default(0);
            $table->unsignedBigInteger('igst_paise')->default(0);
            $table->unsignedBigInteger('total_paise');
            $table->string('sac', 10);
            $table->decimal('gst_rate', 5, 2);
            $table->json('supplier');
            $table->json('recipient');
            $table->string('razorpay_payment_id')->nullable()->unique();
            $table->string('manual_reference', 100)->nullable();
            $table->timestamp('issued_at');
            $table->timestamps();
            $table->index(['merchant_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
        Schema::dropIfExists('subscription_checkouts');
    }
};

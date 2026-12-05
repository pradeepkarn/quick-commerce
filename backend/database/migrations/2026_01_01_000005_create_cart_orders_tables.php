<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App carts and orders: items, payments and refunds (transactions), GST invoices and their numbering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_carts', function (Blueprint $table) {
            $table->id();
            $table->string('owner_key', 128);
            $table->ulid('store_id');
            $table->foreignId('merchant_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreign(['store_id', 'merchant_id'])->references(['id', 'merchant_id'])->on('stores')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('tip')->default(0);
            $table->string('coupon_code', 64)->nullable();
            $table->unsignedBigInteger('address_id')->nullable();
            $table->timestamps();
            $table->unique(['owner_key', 'store_id']);
        });

        Schema::create('customer_cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_cart_id')->constrained('customer_carts')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->unsignedInteger('qty');
            $table->timestamps();
            $table->unique(['customer_cart_id', 'product_variant_id']);
        });

        Schema::create('customer_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('order_number', 32)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->ulid('store_id');
            $table->foreignId('merchant_id')->constrained('seller_profiles');
            $table->foreign(['store_id', 'merchant_id'])->references(['id', 'merchant_id'])->on('stores');
            $table->json('store_snapshot');
            $table->string('delivery_mode')->default('platform_pool');
            $table->string('status', 32)->default('placed');
            $table->string('payment_method', 24);
            $table->string('payment_status', 24)->default('pending');
            $table->unsignedBigInteger('grand_total');
            $table->unsignedInteger('item_count');
            $table->json('bill_snapshot');
            $table->json('address_snapshot');
            $table->json('timeline');
            $table->string('delivery_otp', 6)->nullable();
            $table->text('delivery_instructions')->nullable();
            $table->string('razorpay_order_id', 64)->nullable()->index();
            $table->string('cancel_reason_code', 40)->nullable();
            $table->text('cancel_note')->nullable();
            $table->unsignedTinyInteger('delivery_rating')->nullable();
            $table->unsignedTinyInteger('items_rating')->nullable();
            $table->text('rating_comment')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->index(['merchant_id', 'store_id', 'status', 'created_at'], 'orders_merchant_store_status_created_idx');
        });

        Schema::create('customer_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->foreignId('listing_id')->constrained('listings')->restrictOnDelete();
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('unit_mrp');
            $table->unsignedBigInteger('line_total');
            $table->unsignedBigInteger('line_mrp');
            $table->json('product_snapshot');
            $table->json('variant_snapshot');
            $table->timestamps();
        });

        Schema::create('customer_order_transactions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('gateway', 24);
            $table->string('status', 24);
            $table->unsignedBigInteger('amount');
            $table->string('gateway_order_id', 64)->nullable();
            $table->string('gateway_payment_id', 64)->nullable();
            $table->string('gateway_refund_id', 64)->nullable()->index();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['customer_order_id', 'type']);
        });

        Schema::create('customer_order_invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->unsignedBigInteger('seller_profile_id')->nullable()->index();
            $table->string('series', 40);
            $table->string('invoice_number', 16);
            $table->date('invoice_date');
            $table->json('supplier');
            $table->json('recipient');
            $table->json('lines');
            $table->boolean('inter_state');
            $table->unsignedBigInteger('taxable_total');
            $table->unsignedBigInteger('gst_total');
            $table->unsignedBigInteger('total');
            $table->timestamps();
            $table->unique(['customer_order_id', 'kind', 'seller_profile_id'], 'customer_order_invoices_one_per_supplier');
            $table->unique(['series', 'invoice_number']);
        });

        Schema::create('invoice_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('series', 40);
            $table->string('financial_year', 6);
            $table->unsignedInteger('last_sequence')->default(0);
            $table->timestamps();
            $table->unique(['series', 'financial_year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_sequences');
        Schema::dropIfExists('customer_order_invoices');
        Schema::dropIfExists('customer_order_transactions');
        Schema::dropIfExists('customer_order_items');
        Schema::dropIfExists('customer_orders');
        Schema::dropIfExists('customer_cart_items');
        Schema::dropIfExists('customer_carts');
    }
};

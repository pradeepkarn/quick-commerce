<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('order_number', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('store_id', 64);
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
        });

        Schema::create('customer_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('listing_id');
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
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_order_transactions');
        Schema::dropIfExists('customer_order_items');
        Schema::dropIfExists('customer_orders');
    }
};

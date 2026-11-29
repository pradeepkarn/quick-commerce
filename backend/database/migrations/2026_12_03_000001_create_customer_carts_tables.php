<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_carts', function (Blueprint $table) {
            $table->id();
            $table->string('owner_key', 128);
            $table->string('store_id', 64);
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
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_cart_items');
        Schema::dropIfExists('customer_carts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riders and the delivery of each app order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('riders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            // A merchant's own rider; null is the platform pool. Restrict, so a merchant rider never falls into the pool
            $table->foreignId('merchant_id')->nullable()->index()->constrained('seller_profiles')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('phone', 15);
            $table->string('vehicle_type', 24)->default('bike');
            $table->string('pay_type', 24)->default('commission');
            $table->boolean('is_online')->default(false);
            $table->boolean('is_active')->default(true);
            $table->decimal('current_lat', 10, 7)->nullable();
            $table->decimal('current_lng', 10, 7)->nullable();
            $table->timestamp('location_updated_at')->nullable();
            $table->unsignedBigInteger('cod_cash_in_hand_paise')->default(0);
            $table->timestamps();
        });

        Schema::create('customer_order_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_order_id')->unique()->constrained('customer_orders')->cascadeOnDelete();
            $table->string('provider', 40)->default('own_rider');
            $table->foreignId('rider_id')->nullable()->constrained('riders')->nullOnDelete();
            $table->string('external_tracking_id', 100)->nullable()->index();
            $table->string('status', 32)->default('pending');
            $table->unsignedBigInteger('rider_fee_paise')->default(3500);
            $table->unsignedBigInteger('rider_tip_paise')->default(0);
            $table->unsignedBigInteger('cod_collected_paise')->default(0);
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_order_deliveries');
        Schema::dropIfExists('riders');
    }
};

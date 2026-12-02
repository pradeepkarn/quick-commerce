<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment settings (COD, online gateway) and the gateway webhooks received.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('cod_enabled')->default(true);
            $table->unsignedBigInteger('cod_max_order_paise')->nullable();
            $table->boolean('online_enabled')->default(false);
            $table->string('online_gateway', 30)->nullable();
            $table->string('mode', 10)->default('test');
            $table->unsignedSmallInteger('pending_expiry_minutes')->default(30);
            $table->boolean('cancel_fee_enabled')->default(false);
            $table->unsignedSmallInteger('cancel_free_minutes')->default(60);
            $table->decimal('cancel_fee_percent', 5, 2)->default(2.00);
            $table->decimal('cancel_fee_gst_percent', 5, 2)->default(18.00);
            $table->boolean('hold_enabled')->default(false);
            $table->unsignedSmallInteger('hold_capture_after_hours')->default(72);
            $table->unsignedInteger('hold_gateway_expiry_minutes')->default(5760);
            $table->timestamps();
        });

        Schema::create('payment_webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30);
            $table->string('event_id', 100);
            $table->string('event_type', 60);
            $table->string('payment_id', 100)->nullable();
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['gateway', 'event_id'], 'payment_webhooks_gw_event_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhooks');
        Schema::dropIfExists('payment_settings');
    }
};

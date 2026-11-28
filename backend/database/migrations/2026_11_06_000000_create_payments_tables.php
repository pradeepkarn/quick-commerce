<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Single row, edited in admin (Payment Settings). Gateway keys stay in .env.
        Schema::create('payment_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('cod_enabled')->default(true);
            $table->unsignedBigInteger('cod_max_order_paise')->nullable();
            $table->boolean('online_enabled')->default(false);
            $table->string('online_gateway', 30)->nullable();
            $table->string('mode', 10)->default('test');
            $table->unsignedSmallInteger('pending_expiry_minutes')->default(30);
            $table->timestamps();
        });

        // One row per payment attempt with a gateway; an order can have several, at most one captured
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('gateway', 30);
            $table->string('mode', 10);
            $table->string('gateway_order_id', 100);
            $table->string('gateway_payment_id', 100)->nullable();
            $table->string('method_detail', 30)->nullable();
            $table->unsignedBigInteger('amount_paise');
            $table->char('currency', 3)->default('INR');
            $table->string('status', 20)->default('created');
            $table->string('failure_reason', 500)->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_order_id'], 'payments_gw_order_unique');
            $table->unique(['gateway', 'gateway_payment_id'], 'payments_gw_payment_unique');
            $table->index(['status', 'expires_at'], 'payments_status_expires_idx');
        });

        // Webhooks as received; a repeated event id is stored and processed once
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
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_settings');
    }
};

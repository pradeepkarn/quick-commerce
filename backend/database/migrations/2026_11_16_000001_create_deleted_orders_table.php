<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The deletion log for orders admin deleted permanently (docs/prompts/order-admin-actions.md, O2). No foreign keys,
 * so it outlives the order, the customer and the admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_id', 26)->index();
            $table->string('order_number', 64)->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('status', 40)->nullable();
            $table->string('admin_state', 10)->nullable();
            $table->string('payment_method', 40)->nullable();
            $table->string('payment_status', 40)->nullable();
            $table->bigInteger('grand_total')->default(0);
            $table->timestamp('placed_at')->nullable();
            // Per package: store, GSTIN, status, invoice number, total. Payments: gateway ids, amount, status.
            $table->json('packages')->nullable();
            $table->json('payments')->nullable();
            // How many rows were removed from each table
            $table->json('removed')->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('deleted_by_admin_id')->nullable();
            $table->string('deleted_by_name')->nullable();
            $table->timestamp('deleted_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_orders');
    }
};

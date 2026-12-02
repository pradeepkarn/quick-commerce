<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds an admin gives on a delivered app order (missing, damaged or wrong items), and the GST credit note each
 * seller issues against its goods invoice for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_order_refunds', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->foreignUlid('transaction_id')->nullable()->constrained('customer_order_transactions')->nullOnDelete();
            $table->string('reason_code', 40);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('amount')->comment('paise paid back to the customer');
            $table->json('lines')->comment('order_item_id, seller_profile_id, qty, item_value, refund_amount per item');
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('customer_order_credit_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('refund_id')->constrained('customer_order_refunds')->cascadeOnDelete();
            $table->foreignUlid('invoice_id')->constrained('customer_order_invoices')->cascadeOnDelete();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('seller_profile_id')->index();
            $table->string('series', 40);
            $table->string('credit_note_number', 16);
            $table->date('credit_note_date');
            $table->json('supplier');
            $table->json('recipient');
            $table->json('lines');
            $table->boolean('inter_state');
            $table->unsignedBigInteger('taxable_total');
            $table->unsignedBigInteger('gst_total');
            $table->unsignedBigInteger('total');
            $table->timestamps();
            $table->unique(['refund_id', 'invoice_id']);
            $table->unique(['series', 'credit_note_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_order_credit_notes');
        Schema::dropIfExists('customer_order_refunds');
    }
};

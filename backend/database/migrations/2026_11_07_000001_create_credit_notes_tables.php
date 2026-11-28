<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GST credit notes (Section 34): issued by the seller against an invoiced seller order when units are returned,
 * not delivered, cancelled, RTO or lost. Numbered per seller per financial year, apart from invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_credit_note_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_profile_id');
            $table->string('financial_year', 6); // e.g. "2627"
            $table->unsignedInteger('last_sequence')->default(0);
            $table->timestamps();

            $table->unique(['seller_profile_id', 'financial_year'], 'seller_cn_fy_unique');
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('credit_note_number', 16)->unique();
            $table->date('credit_note_date');
            $table->string('financial_year', 6);
            $table->string('seller_order_id', 26)->index();
            $table->string('order_id', 26)->index();
            $table->unsignedBigInteger('seller_profile_id');
            $table->string('invoice_number', 16);
            $table->date('invoice_date')->nullable();
            $table->string('reason', 30);
            // What caused it: a customer refund, or the seller order's status change
            $table->string('source_type', 40);
            $table->string('source_id', 64);
            $table->string('place_of_supply', 100);
            $table->boolean('is_inter_state');
            $table->unsignedBigInteger('taxable_paise');
            $table->unsignedBigInteger('gst_paise');
            $table->unsignedBigInteger('total_paise');
            $table->timestamps();

            $table->unique(['source_type', 'source_id']);
            $table->index(['seller_profile_id', 'credit_note_date']);
        });

        Schema::create('credit_note_items', function (Blueprint $table) {
            $table->id();
            $table->string('credit_note_id', 26)->index();
            $table->unsignedBigInteger('order_item_id')->index();
            $table->unsignedInteger('units');
            $table->string('hsn_code', 20)->nullable();
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->unsignedBigInteger('taxable_paise');
            $table->unsignedBigInteger('gst_paise');
            $table->unsignedBigInteger('total_paise');
            $table->timestamps();

            $table->foreign('credit_note_id')->references('id')->on('credit_notes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_items');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('seller_credit_note_sequences');
    }
};

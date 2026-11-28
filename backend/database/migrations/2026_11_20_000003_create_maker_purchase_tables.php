<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Artisan makers A3 (docs/prompts/artisan-makers.md): purchase orders to makers, their lines, and each maker's running
 * account (purchases held then due, purchase returns, payments). Only new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maker_purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique(); // MPO-2026-0001
            $t->foreignId('maker_id')->constrained('makers');
            // raised, in_production, dispatched, received, qc_passed, qc_failed, cancelled
            $t->string('status', 20)->default('raised')->index();
            $t->string('order_id', 26)->nullable()->index(); // the customer order it was raised for; null = stock
            $t->unsignedBigInteger('total_paise')->default(0);
            $t->timestamp('dispatched_at')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamp('qc_at')->nullable();
            $t->string('qc_note', 500)->nullable();
            $t->string('voucher_number', 20)->nullable()->unique(); // PV-2026-0001, when QC passed
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('maker_purchase_order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_order_id')->constrained('maker_purchase_orders')->cascadeOnDelete();
            $t->foreignId('maker_order_item_id')->nullable()->unique()->constrained('maker_order_items')->nullOnDelete();
            $t->unsignedBigInteger('listing_id')->nullable();
            $t->string('title', 255);
            $t->unsignedInteger('qty');
            $t->unsignedInteger('returned_qty')->default(0);
            $t->unsignedBigInteger('unit_payout_paise');
            $t->timestamps();
        });

        // Never edited once written, except a purchase moving from on hold to due
        Schema::create('maker_ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maker_id')->constrained('makers');
            $t->string('type', 20); // purchase, purchase_return, payment
            $t->bigInteger('amount_paise'); // + Khilauna owes the maker, - it owes less
            $t->foreignId('purchase_order_id')->nullable()->constrained('maker_purchase_orders')->nullOnDelete();
            $t->foreignId('purchase_order_line_id')->nullable()->constrained('maker_purchase_order_lines')->nullOnDelete();
            $t->string('status', 20)->nullable(); // purchases: on_hold, due
            $t->timestamp('due_at')->nullable(); // purchases: when it may be paid (return window closed, or the 44-day cap)
            $t->timestamp('cap_at')->nullable(); // purchases: never later than this (44 days after receipt)
            $t->string('document_number', 20)->nullable()->unique(); // DN-2026-0001 for a purchase return
            $t->string('utr', 64)->nullable(); // payments
            $t->date('paid_on')->nullable();
            $t->string('note', 500)->nullable();
            $t->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamps();
            $t->index(['maker_id', 'type', 'status']);
        });

        Schema::create('maker_document_sequences', function (Blueprint $t) {
            $t->string('kind', 10); // MPO, PV, DN
            $t->unsignedSmallInteger('year');
            $t->unsignedInteger('last')->default(0);
            $t->primary(['kind', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maker_document_sequences');
        Schema::dropIfExists('maker_ledger_entries');
        Schema::dropIfExists('maker_purchase_order_lines');
        Schema::dropIfExists('maker_purchase_orders');
    }
};

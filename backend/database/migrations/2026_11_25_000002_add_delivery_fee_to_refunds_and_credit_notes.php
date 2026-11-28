<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Delivery charges D2 (docs/prompts/delivery-charges.md): a refund can give the delivery charge back, and a credit note
 * can credit it (a line with no order item).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_refunds', function (Blueprint $t) {
            $t->unsignedInteger('delivery_fee_paise')->default(0);
        });

        Schema::table('credit_note_items', function (Blueprint $t) {
            $t->unsignedBigInteger('order_item_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('customer_refunds', fn (Blueprint $t) => $t->dropColumn('delivery_fee_paise'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Settlement pricing F3 (docs/prompts/settlement-pricing.md): the shipping built into a price is Khilauna's, not the
 * seller's. A listing remembers how much of its price is shipping; an order item keeps that part per unit. Only new
 * columns, both empty or 0, so nothing changes until settlement pricing is live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $t) {
            $t->unsignedInteger('price_shipping_paise')->nullable();
        });

        Schema::table('order_items', function (Blueprint $t) {
            $t->unsignedInteger('unit_logistics_paise')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn('unit_logistics_paise'));
        Schema::table('listings', fn (Blueprint $t) => $t->dropColumn('price_shipping_paise'));
    }
};

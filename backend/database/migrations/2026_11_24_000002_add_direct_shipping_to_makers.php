<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers A5c (docs/prompts/artisan-makers.md): a maker's products can ship from the maker's own pickup address
 * on the seller's behalf. Only new columns; the switch starts off for every maker.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('makers', function (Blueprint $t) {
            $t->boolean('ships_from_own_address')->default(false);
        });

        Schema::table('maker_purchase_orders', function (Blueprint $t) {
            // The customer's package the maker packs and hands to the courier themselves (a ULID, so a string)
            $t->string('seller_order_id', 36)->nullable()->index();
            $t->boolean('ships_direct')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('maker_purchase_orders', fn (Blueprint $t) => $t->dropColumn(['seller_order_id', 'ships_direct']));
        Schema::table('makers', fn (Blueprint $t) => $t->dropColumn('ships_from_own_address'));
    }
};

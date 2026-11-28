<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Settlement pricing F2 (docs/prompts/settlement-pricing.md): each listing remembers what the seller gets, and every
 * price change is logged. Only new things; prices are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $t) {
            $t->unsignedInteger('settlement_paise')->nullable();
        });

        Schema::create('listing_price_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('listing_id')->index();
            $t->unsignedInteger('old_price_paise');
            $t->unsignedInteger('new_price_paise');
            $t->unsignedInteger('settlement_paise')->nullable();
            $t->unsignedInteger('shipping_paise')->nullable();
            // seller | system (fees or courier prices changed)
            $t->string('source', 20);
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_price_changes');
        Schema::table('listings', fn (Blueprint $t) => $t->dropColumn('settlement_paise'));
    }
};

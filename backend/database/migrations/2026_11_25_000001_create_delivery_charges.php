<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Delivery charges D1 (docs/prompts/delivery-charges.md): what the customer pays to have a package delivered, from its
 * packed weight. Only new things; the switch starts off, so every total stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_charge_settings', function (Blueprint $t) {
            $t->id();
            $t->boolean('enabled')->default(false);
            $t->unsignedInteger('first_slab_grams')->default(500);
            $t->unsignedInteger('first_slab_paise')->default(9900);
            $t->unsignedInteger('second_slab_grams')->default(1000);
            $t->unsignedInteger('second_slab_paise')->default(12900);
            $t->unsignedInteger('step_grams')->default(500);
            $t->unsignedInteger('step_paise')->default(4000);
            $t->unsignedInteger('free_above_paise')->nullable()->default(49900);
            $t->unsignedInteger('free_up_to_grams')->default(1000);
            $t->timestamps();
        });
        DB::table('delivery_charge_settings')->insert(['created_at' => now(), 'updated_at' => now()]);

        Schema::table('verticals', function (Blueprint $t) {
            $t->boolean('is_heavy')->default(false);
        });

        Schema::table('seller_orders', function (Blueprint $t) {
            $t->unsignedInteger('delivery_fee')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('seller_orders', fn (Blueprint $t) => $t->dropColumn('delivery_fee'));
        Schema::table('verticals', fn (Blueprint $t) => $t->dropColumn('is_heavy'));
        Schema::dropIfExists('delivery_charge_settings');
    }
};

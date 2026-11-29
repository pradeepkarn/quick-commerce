<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Product form P1 (docs/prompts/product-form.md in the Sprynt root): what a product form for any product type needs.
 * New, empty columns only; nothing existing changes.
 *
 * - products.food_mark: veg / non_veg / egg on food (null = not food), shown on every product card
 * - product_variants.net_quantity + unit: each size has its own (500 g and 1 kg of one product); the product's own
 *   net quantity stays as the default for one-size products
 * - listings.max_per_order: most one customer may buy of this size in one order (null = the store default)
 * - seller_product_declarations.fssai_licence: the food licence on the label, asked when the type needs it
 * - verticals.requires_fssai: the type is food, so its listings need an FSSAI licence (like requires_bis for toys)
 * - vertical_attributes.group + help: the heading a field sits under on the form, and one line of help under it
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('food_mark', 10)->nullable();
        });

        Schema::table('product_variants', function (Blueprint $t) {
            $t->decimal('net_quantity', 12, 3)->nullable();
            $t->string('net_quantity_unit', 10)->nullable();
        });

        Schema::table('listings', function (Blueprint $t) {
            $t->unsignedSmallInteger('max_per_order')->nullable();
        });

        Schema::table('seller_product_declarations', function (Blueprint $t) {
            $t->string('fssai_licence', 20)->nullable();
        });

        Schema::table('verticals', function (Blueprint $t) {
            $t->boolean('requires_fssai')->default(false);
        });

        Schema::table('vertical_attributes', function (Blueprint $t) {
            $t->string('group', 60)->nullable();
            $t->string('help', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vertical_attributes', fn (Blueprint $t) => $t->dropColumn(['group', 'help']));
        Schema::table('verticals', fn (Blueprint $t) => $t->dropColumn('requires_fssai'));
        Schema::table('seller_product_declarations', fn (Blueprint $t) => $t->dropColumn('fssai_licence'));
        Schema::table('listings', fn (Blueprint $t) => $t->dropColumn('max_per_order'));
        Schema::table('product_variants', fn (Blueprint $t) => $t->dropColumn(['net_quantity', 'net_quantity_unit']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('food_mark'));
    }
};

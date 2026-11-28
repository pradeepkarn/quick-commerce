<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Artisan makers A2 (docs/prompts/artisan-makers.md): the rates, which listings a maker supplies, what each order
 * line owes its maker, and a maker's story page. Only new tables and new columns on the new `makers` table: no
 * existing table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row: how Khilauna works out what it pays a maker
        Schema::create('maker_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('house_seller_profile_id')->nullable()->constrained('seller_profiles')->nullOnDelete();
            $t->decimal('fee_percent', 5, 2)->default(15);
            $t->decimal('gateway_percent', 5, 2)->default(2);
            $t->json('shipping_slabs')->nullable(); // [{up_to_grams, paise}], smallest first
            $t->unsignedInteger('extra_per_500g_paise')->default(4000); // above the last slab
            $t->unsignedInteger('min_payout_paise')->default(5000);
            $t->json('handicraft_vertical_ids')->nullable(); // product types a handmade maker without GST may supply
            $t->timestamps();
        });

        // A listing of the house seller that a maker supplies
        Schema::create('maker_listings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('listing_id')->unique()->constrained('listings')->cascadeOnDelete();
            $t->foreignId('maker_id')->constrained('makers')->cascadeOnDelete();
            $t->timestamp('made_by_hand_declared_at')->nullable();
            $t->foreignId('declared_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamp('approved_at')->nullable(); // the "Handmade by …" badge shows only once approved
            $t->foreignId('approved_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamps();
        });

        // What an order line owes its maker, fixed when the order is placed
        Schema::create('maker_order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_item_id')->unique();
            $t->foreign('order_item_id')->references('id')->on('order_items')->cascadeOnDelete();
            $t->foreignId('maker_id')->constrained('makers');
            $t->string('tax_model', 30)->nullable();
            $t->unsignedInteger('qty');
            $t->unsignedBigInteger('unit_price_paise');
            $t->unsignedBigInteger('unit_payout_paise');
            $t->json('breakdown');
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::table('makers', function (Blueprint $t) {
            $t->string('slug', 140)->nullable()->unique()->after('name');
            $t->text('story')->nullable()->after('notes');
            $t->string('story_photo')->nullable()->after('story'); // public disk
        });
    }

    public function down(): void
    {
        Schema::table('makers', function (Blueprint $t) {
            $t->dropUnique(['slug']);
            $t->dropColumn(['slug', 'story', 'story_photo']);
        });
        Schema::dropIfExists('maker_order_items');
        Schema::dropIfExists('maker_listings');
        Schema::dropIfExists('maker_settings');
    }
};

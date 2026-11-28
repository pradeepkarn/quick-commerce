<?php

use App\Orders\Data\SellerPickupSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders carry their own copy of the seller's details (docs/prompts/seller-snapshot.md), and courier warehouses are
 * registered per seller, courier and pickup address instead of once per seller. Existing registrations are tagged
 * with the fingerprint of the seller's current pickup address, which is the address they were registered from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_orders', function (Blueprint $table) {
            $table->json('seller_snapshot')->nullable()->after('invoice_supplier');
        });

        DB::table('seller_shipping_profiles')->orderBy('id')->each(function (object $row) {
            $seller = DB::table('seller_profiles')->where('id', $row->seller_profile_id)->first();
            if (! $seller) {
                return;
            }
            DB::table('seller_shipping_profiles')->where('id', $row->id)->update([
                'address_hash' => SellerPickupSnapshot::fingerprintOf(
                    $seller->pickup_address_line1, $seller->pickup_address_line2, $seller->pickup_city,
                    $seller->pickup_state, $seller->pickup_postal_code, $seller->pickup_country ?: 'India',
                ),
            ]);
        });

        Schema::table('seller_shipping_profiles', function (Blueprint $table) {
            $table->dropUnique('seller_shipping_profiles_seller_provider_unique');
            $table->unique(['seller_profile_id', 'provider', 'address_hash'], 'seller_shipping_profiles_seller_provider_address_unique');
        });
    }

    public function down(): void
    {
        Schema::table('seller_shipping_profiles', function (Blueprint $table) {
            $table->dropUnique('seller_shipping_profiles_seller_provider_address_unique');
            $table->unique(['seller_profile_id', 'provider'], 'seller_shipping_profiles_seller_provider_unique');
        });

        Schema::table('seller_orders', function (Blueprint $table) {
            $table->dropColumn('seller_snapshot');
        });
    }
};

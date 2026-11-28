<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Made-to-order products: which details a customer gives (names, a date, a photo) on the product, and what they
     * gave on the cart line and the order item.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('personalisation')->nullable()->after('specs');
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->json('personalisation')->nullable();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->json('personalisation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('personalisation'));
        Schema::table('cart_items', fn (Blueprint $table) => $table->dropColumn('personalisation'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('personalisation'));
    }
};

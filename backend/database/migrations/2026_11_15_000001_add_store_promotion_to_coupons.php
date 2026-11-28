<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A coupon can be promoted on the store: a slim bar at the top of every page and a hint at checkout show its message
 * and code while it is active (one featured coupon at a time).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->boolean('featured')->default(false)->after('first_order_only');
            $table->string('promo_text', 140)->nullable()->after('featured');
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn(['featured', 'promo_text']);
        });
    }
};

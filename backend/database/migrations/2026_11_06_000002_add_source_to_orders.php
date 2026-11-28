<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the order came from ("cart" or "buy_now"): an online order clears the cart only once it is paid
        Schema::table('orders', function (Blueprint $table) {
            $table->string('source', 20)->default('cart')->after('checkout_intent_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};

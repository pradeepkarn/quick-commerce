<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cancellation fee after a free window (docs/prompts/cancellation-fee.md, C2): the gateway charge kept when a customer
 * cancelled a paid package after the window. Only a new empty column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_refunds', function (Blueprint $t) {
            $t->unsignedInteger('cancellation_fee_paise')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_refunds', fn (Blueprint $t) => $t->dropColumn('cancellation_fee_paise'));
    }
};

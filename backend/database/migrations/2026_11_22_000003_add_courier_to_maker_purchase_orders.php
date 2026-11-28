<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers A4c (docs/prompts/artisan-makers.md): the maker marks a purchase order "being made" and "sent", with
 * the courier and tracking number typed by hand. Only new empty columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maker_purchase_orders', function (Blueprint $t) {
            $t->string('courier_name', 80)->nullable();
            $t->string('tracking_number', 80)->nullable();
            // Who marked it being made / sent: maker (their page) or admin
            $t->string('updated_by', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maker_purchase_orders', fn (Blueprint $t) => $t->dropColumn(['courier_name', 'tracking_number', 'updated_by']));
    }
};

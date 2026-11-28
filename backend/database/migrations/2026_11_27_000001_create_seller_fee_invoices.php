<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Fee invoices (docs/prompts/fee-invoices.md): Khilauna's monthly GST tax invoice to each seller for the fees it
 * charged (commission, closing, collection and shipping fees). New tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_fee_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_number', 16)->unique();
            $t->string('financial_year', 4);
            $t->char('period', 7); // YYYY-MM
            $t->date('invoice_date');
            $t->unsignedBigInteger('seller_profile_id')->index();
            $t->json('supplier');
            $t->json('recipient');
            $t->string('place_of_supply', 60);
            $t->boolean('is_inter_state');
            $t->json('lines');
            $t->bigInteger('taxable_paise');
            $t->bigInteger('gst_paise');
            $t->bigInteger('total_paise');
            // GST on these fees as actually taken from the seller's payouts, for reconciling
            $t->bigInteger('ledger_gst_paise');
            $t->timestamps();

            $t->unique(['seller_profile_id', 'period']);
        });

        Schema::create('fee_invoice_sequences', function (Blueprint $t) {
            $t->id();
            $t->string('financial_year', 4)->unique();
            $t->unsignedInteger('last_sequence')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_invoice_sequences');
        Schema::dropIfExists('seller_fee_invoices');
    }
};

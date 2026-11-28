<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The seller's legal name, GSTIN and address as they were when the invoice was issued, so a reprinted invoice or
 * credit note never changes after the seller edits their profile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_orders', function (Blueprint $table) {
            $table->json('invoice_supplier')->nullable()->after('invoice_date');
        });
    }

    public function down(): void
    {
        Schema::table('seller_orders', function (Blueprint $table) {
            $table->dropColumn('invoice_supplier');
        });
    }
};

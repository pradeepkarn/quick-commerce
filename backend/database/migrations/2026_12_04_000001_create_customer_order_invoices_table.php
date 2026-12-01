<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * GST tax invoices for app orders (App\Orders\Services\AppOrderInvoiceService): one per seller for the goods, and
     * one from the platform for its delivery, small-cart and handling fees. Every line is saved as issued.
     */
    public function up(): void
    {
        Schema::create('invoice_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('series', 40);           // "seller:12" or "platform"
            $table->string('financial_year', 6);    // "2627"
            $table->unsignedInteger('last_sequence')->default(0);
            $table->timestamps();

            $table->unique(['series', 'financial_year']);
        });

        Schema::create('customer_order_invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_order_id')->constrained('customer_orders')->cascadeOnDelete();
            $table->string('kind', 10);                         // goods | fees
            $table->unsignedBigInteger('seller_profile_id')->nullable()->index();
            $table->string('series', 40);
            $table->string('invoice_number', 16);              // GST: at most 16 characters, unique per supplier and year
            $table->date('invoice_date');
            $table->json('supplier');                           // legal_name, gstin, address, state
            $table->json('recipient');                          // name, lines, state
            $table->json('lines');                              // description, code (HSN/SAC), qty, rate, taxable, gst, total
            $table->boolean('inter_state');
            $table->unsignedBigInteger('taxable_total');
            $table->unsignedBigInteger('gst_total');
            $table->unsignedBigInteger('total');
            $table->timestamps();

            $table->unique(['series', 'invoice_number']);
            $table->unique(['customer_order_id', 'kind', 'seller_profile_id'], 'customer_order_invoices_one_per_supplier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_order_invoices');
        Schema::dropIfExists('invoice_sequences');
    }
};

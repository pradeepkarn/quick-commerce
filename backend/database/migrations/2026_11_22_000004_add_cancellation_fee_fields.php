<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cancellation fee after a free window (docs/prompts/cancellation-fee.md, C1): the gateway's own fee on each payment,
 * and the settings. Only new columns; the switch starts off, so nothing changes for customers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            // Razorpay: `fee` is its whole charge including GST; `tax` is the GST part of it (paise)
            $t->unsignedInteger('gateway_fee_paise')->nullable();
            $t->unsignedInteger('gateway_tax_paise')->nullable();
        });

        Schema::table('payment_settings', function (Blueprint $t) {
            $t->boolean('cancel_fee_enabled')->default(false);
            $t->unsignedSmallInteger('cancel_free_minutes')->default(60);
            // Used when a payment has no fee recorded: percent of the amount, plus GST on that
            $t->decimal('cancel_fee_percent', 5, 2)->default(2);
            $t->decimal('cancel_fee_gst_percent', 5, 2)->default(18);
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['gateway_fee_paise', 'gateway_tax_paise']));
        Schema::table('payment_settings', fn (Blueprint $t) => $t->dropColumn(['cancel_fee_enabled', 'cancel_free_minutes', 'cancel_fee_percent', 'cancel_fee_gst_percent']));
    }
};

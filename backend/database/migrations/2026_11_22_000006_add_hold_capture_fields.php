<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Hold, then capture (docs/prompts/hold-capture.md): an online payment can be authorised at checkout and captured when
 * the order is packed. Only new columns; the switch starts off, so payments are captured at once as today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            // `manual` when the gateway order was made to hold the payment instead of capturing it at once
            $t->string('capture_mode', 10)->nullable();
            $t->timestamp('held_at')->nullable();
            $t->timestamp('capture_by')->nullable()->index();
            $t->text('capture_error')->nullable();
            $t->timestamp('hold_released_at')->nullable();
        });

        Schema::table('payment_settings', function (Blueprint $t) {
            $t->boolean('hold_enabled')->default(false);
            $t->unsignedSmallInteger('hold_capture_after_hours')->default(72);
            $t->unsignedInteger('hold_gateway_expiry_minutes')->default(5760);
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['capture_mode', 'held_at', 'capture_by', 'capture_error', 'hold_released_at']));
        Schema::table('payment_settings', fn (Blueprint $t) => $t->dropColumn(['hold_enabled', 'hold_capture_after_hours', 'hold_gateway_expiry_minutes']));
    }
};

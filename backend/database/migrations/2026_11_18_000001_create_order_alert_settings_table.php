<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who gets the owner's order alerts and which ones (docs/prompts/order-alerts.md, R3). One row, edited in Admin →
 * Settings → Email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_alert_settings', function (Blueprint $t) {
            $t->id();
            $t->json('recipients')->nullable();
            $t->json('kinds')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_alert_settings');
    }
};

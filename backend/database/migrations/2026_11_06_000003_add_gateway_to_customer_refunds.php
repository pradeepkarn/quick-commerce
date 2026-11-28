<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Refunds of online orders go back to the original payment method through the gateway
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->string('gateway', 30)->nullable()->after('status');
            $table->string('gateway_refund_id', 100)->nullable()->after('gateway');
            $table->string('gateway_status', 20)->nullable()->after('gateway_refund_id');
            $table->unique(['gateway', 'gateway_refund_id'], 'customer_refunds_gw_refund_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->dropUnique('customer_refunds_gw_refund_unique');
            $table->dropColumn(['gateway', 'gateway_refund_id', 'gateway_status']);
        });
    }
};

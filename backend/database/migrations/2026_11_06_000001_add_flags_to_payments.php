<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Something admin must look at: late_capture, amount_mismatch, duplicate_capture, refund_failed
            $table->string('flag', 30)->nullable()->after('failure_reason');
            $table->string('flag_note', 500)->nullable()->after('flag');
            // Automatic full refund of a payment that could not be used (late or duplicate capture)
            $table->string('gateway_refund_id', 100)->nullable()->after('flag_note');
            $table->index('flag', 'payments_flag_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_flag_idx');
            $table->dropColumn(['flag', 'flag_note', 'gateway_refund_id']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Admin marks a flagged payment as dealt with; the flag stays for the record
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('flag_resolved_at')->nullable()->after('flag_note');
            $table->unsignedBigInteger('flag_resolved_by_admin_id')->nullable()->after('flag_resolved_at');
        });

        // One row per daily check of our payments against the gateway's records
        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30);
            $table->string('mode', 10);
            $table->date('for_date');
            $table->unsignedInteger('gateway_captured')->default(0);
            $table->unsignedInteger('matched')->default(0);
            $table->json('issues');
            $table->timestamps();

            $table->unique(['gateway', 'mode', 'for_date'], 'payment_recon_gw_mode_date_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['flag_resolved_at', 'flag_resolved_by_admin_id']);
        });
    }
};

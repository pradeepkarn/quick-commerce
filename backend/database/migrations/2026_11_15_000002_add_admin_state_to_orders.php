<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin order actions (docs/prompts/order-admin-actions.md): an order can be marked as a test order or archived, which
 * hides it from everyone but admin. The state is kept on the order and copied onto its seller orders, so every module
 * can leave such orders out with a cheap check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('admin_state', 10)->nullable()->index();
            $table->string('admin_state_reason', 500)->nullable();
            $table->timestamp('admin_state_at')->nullable();
            $table->foreignId('admin_state_by')->nullable()->constrained('admins')->nullOnDelete();
        });

        Schema::table('seller_orders', function (Blueprint $table) {
            $table->string('admin_state', 10)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('seller_orders', function (Blueprint $table) {
            $table->dropIndex(['admin_state']);
            $table->dropColumn('admin_state');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admin_state_by');
            $table->dropIndex(['admin_state']);
            $table->dropColumn(['admin_state', 'admin_state_reason', 'admin_state_at']);
        });
    }
};

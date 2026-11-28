<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the seller paused an offer (docs/google-shopping.md). A recently paused product stays in the Google Shopping
 * feed as out of stock, so it keeps its approval; an offer switched off by anyone else (admin, import) has no date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn('paused_at');
        });
    }
};

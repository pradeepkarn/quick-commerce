<?php

use App\Enums\ListingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Offers switched off after the seller Pause button went live (2026-11-08 23:35 IST, 18:05 UTC) were paused by
 * their sellers, before pauses had a date. Give them one, so they stay in the Google Shopping feed as out of stock.
 * Older switch-offs (the Giftkidukan lamps held back on 2026-11-02) stay without one and out of the feed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('listings')
            ->where('status', ListingStatus::Inactive->value)
            ->whereNull('paused_at')
            ->whereNull('deleted_at')
            ->where('updated_at', '>=', '2026-11-08 18:05:08')
            ->update(['paused_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        // Nothing to undo: a pause date only keeps a paused product in the feed as out of stock
    }
};

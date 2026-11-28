<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * "Fill from my existing listing" was removed on the owner's request (10 Nov 2026). Its two tables were never used
 * (both empty on the live site when it was removed), so they go too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('product_content_sources');
        Schema::dropIfExists('listing_import_settings');
    }

    public function down(): void
    {
        // Nothing to bring back: the feature and its tables are gone
    }
};

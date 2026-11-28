<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta Pixel for Instagram and Facebook ads (App\Insights\MetaPixel). Empty means the Pixel is off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insight_settings', function (Blueprint $table) {
            $table->string('meta_pixel_id', 20)->nullable()->after('banner_version');
        });
    }

    public function down(): void
    {
        Schema::table('insight_settings', function (Blueprint $table) {
            $table->dropColumn('meta_pixel_id');
        });
    }
};

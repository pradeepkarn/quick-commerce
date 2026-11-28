<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            // Upright pixel size of the original, for width/height attributes
            $table->unsignedSmallInteger('width')->nullable()->after('path');
            $table->unsignedSmallInteger('height')->nullable()->after('width');
            // WebP widths generated beside the original; null = not processed yet, [] = nothing to generate (SVG, missing, unreadable)
            $table->json('resized_widths')->nullable()->after('height');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->dropColumn(['width', 'height', 'resized_widths']);
        });
    }
};

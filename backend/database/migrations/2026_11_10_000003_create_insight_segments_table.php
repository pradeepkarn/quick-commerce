<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor insights T3 (docs/prompts/visitor-insights.md): saved segments, and a switch for on-site recommendations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insight_segments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->json('rules');
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->timestamps();
        });

        Schema::table('insight_settings', function (Blueprint $table) {
            $table->boolean('recommendations_enabled')->default(true)->after('tracking_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('insight_settings', function (Blueprint $table) {
            $table->dropColumn('recommendations_enabled');
        });
        Schema::dropIfExists('insight_segments');
    }
};

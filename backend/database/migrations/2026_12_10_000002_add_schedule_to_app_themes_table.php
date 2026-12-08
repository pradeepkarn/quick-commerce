<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_themes', function (Blueprint $table): void {
            $table->timestamp('starts_at')->nullable()->after('is_active');
            $table->timestamp('ends_at')->nullable()->after('starts_at');
            $table->index(['starts_at', 'ends_at'], 'app_themes_schedule');
        });
    }

    public function down(): void
    {
        Schema::table('app_themes', function (Blueprint $table): void {
            $table->dropIndex('app_themes_schedule');
            $table->dropColumn(['starts_at', 'ends_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_api_tokens', function (Blueprint $table) {
            $table->string('app', 20)->default('customer')->after('device_name');
            $table->index(['user_id', 'app']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_api_tokens', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'app']);
            $table->dropColumn('app');
        });
    }
};

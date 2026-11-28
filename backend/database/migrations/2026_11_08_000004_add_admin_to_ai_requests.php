<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff use AI too (blog drafts), so an AI request belongs to a seller or to an admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('seller_profile_id')->nullable()->change();
            $table->foreignId('admin_id')->nullable()->after('seller_profile_id')->constrained('admins')->nullOnDelete();
            $table->index(['admin_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->dropIndex(['admin_id', 'created_at']);
            $table->dropConstrainedForeignId('admin_id');
        });
    }
};

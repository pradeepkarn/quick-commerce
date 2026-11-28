<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI help for sellers: an admin switch and optional daily limit per seller, and a log of every AI request (who,
 * which product, which provider, whether it worked) that the limits count from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->boolean('ai_enabled')->default(false)->after('declaration_accepted_at');
            $table->unsignedInteger('ai_daily_limit')->nullable()->after('ai_enabled');
        });

        Schema::create('ai_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('feature', 40); // product_copy, category_suggest
            $table->string('model', 100)->nullable(); // provider:model
            $table->string('status', 20); // succeeded, failed
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['seller_profile_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_requests');

        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->dropColumn(['ai_enabled', 'ai_daily_limit']);
        });
    }
};

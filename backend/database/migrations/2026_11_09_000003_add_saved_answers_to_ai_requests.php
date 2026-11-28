<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every AI answer is kept (AiAccess). One that never reached anyone (it arrived after the page had stopped waiting)
 * answers the same question again for free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            // sha256 of the exact question: model, instructions, prompt, photos and answer format
            $table->char('input_key', 64)->nullable()->after('model');
            $table->longText('response')->nullable()->after('error');
            // When the answer reached the person who asked; an answer never delivered (it came back after the page
            // stopped waiting) is reused for the same question instead of paying again
            $table->timestamp('delivered_at')->nullable()->after('response');
            $table->index(['feature', 'input_key']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->dropIndex(['feature', 'input_key']);
            $table->dropColumn(['input_key', 'response', 'delivered_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers (docs/prompts/artisan-makers.md): makers edit their product until it goes live, and again when admin
 * opens a live one for changes. When they last edited after sending, when admin opened it (and who), and when the
 * photos last changed. New, empty columns only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maker_submissions', function (Blueprint $t) {
            $t->timestamp('edited_after_send_at')->nullable();
            $t->timestamp('edit_unlocked_at')->nullable();
            $t->unsignedBigInteger('edit_unlocked_by_admin_id')->nullable();
            $t->string('edit_unlock_note', 500)->nullable();
            $t->timestamp('photos_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maker_submissions', fn (Blueprint $t) => $t->dropColumn(['edited_after_send_at', 'edit_unlocked_at', 'edit_unlocked_by_admin_id', 'edit_unlock_note', 'photos_changed_at']));
    }
};

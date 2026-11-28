<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers A4a (docs/prompts/artisan-makers.md): makers sign in to their own page with mobile and PIN.
 * Only new empty columns; existing rows are not changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('makers', function (Blueprint $t) {
            $t->string('pin_hash')->nullable();
            $t->boolean('pin_must_change')->default(true);
            $t->timestamp('pin_set_at')->nullable();
            $t->foreignId('pin_set_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->unsignedTinyInteger('pin_failed_attempts')->default(0);
            $t->timestamp('pin_locked_until')->nullable();
            $t->timestamp('last_signed_in_at')->nullable();
            $t->string('language', 2)->nullable();
            $t->rememberToken();
        });
    }

    public function down(): void
    {
        Schema::table('makers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('pin_set_by_admin_id');
            $t->dropColumn(['pin_hash', 'pin_must_change', 'pin_set_at', 'pin_failed_attempts', 'pin_locked_until', 'last_signed_in_at', 'language', 'remember_token']);
        });
    }
};

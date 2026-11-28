<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Artisan makers (docs/prompts/artisan-makers.md): admin can open or close the /sell-handmade sign-up form, with a
 * message shown while it is closed. Only new columns on the module's own settings table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maker_settings', function (Blueprint $t) {
            $t->boolean('signup_open')->default(true)->after('handicraft_vertical_ids');
            $t->string('signup_closed_message', 500)->nullable()->after('signup_open');
        });
    }

    public function down(): void
    {
        Schema::table('maker_settings', function (Blueprint $t) {
            $t->dropColumn(['signup_open', 'signup_closed_message']);
        });
    }
};

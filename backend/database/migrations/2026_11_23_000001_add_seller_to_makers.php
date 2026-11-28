<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers A5a (docs/prompts/artisan-makers.md): each maker sells through a seller account the owner chooses;
 * empty = the default seller in Makers → Rates. Only a new empty column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('makers', function (Blueprint $t) {
            $t->foreignId('seller_profile_id')->nullable()->constrained('seller_profiles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('makers', fn (Blueprint $t) => $t->dropConstrainedForeignId('seller_profile_id'));
    }
};

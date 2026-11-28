<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers (docs/prompts/artisan-makers.md): the packed box of a submitted piece, so shipping is charged on its
 * size when that weighs more than the piece (couriers bill L × W × H ÷ 5000 kg). New, empty columns only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maker_submissions', function (Blueprint $t) {
            $t->unsignedSmallInteger('box_length_cm')->nullable();
            $t->unsignedSmallInteger('box_width_cm')->nullable();
            $t->unsignedSmallInteger('box_height_cm')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maker_submissions', fn (Blueprint $t) => $t->dropColumn(['box_length_cm', 'box_width_cm', 'box_height_cm']));
    }
};

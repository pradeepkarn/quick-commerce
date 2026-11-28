<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers A5b (docs/prompts/artisan-makers.md): the artisan's own pickup address, set on their page, used when
 * their products ship from them (A5c). Only new empty columns; the street, landmark and phone are stored encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('makers', function (Blueprint $t) {
            $t->string('pickup_name', 120)->nullable();
            $t->text('pickup_address')->nullable();
            $t->text('pickup_landmark')->nullable();
            $t->string('pickup_city', 80)->nullable();
            $t->string('pickup_district', 100)->nullable();
            $t->string('pickup_state', 60)->nullable();
            $t->string('pickup_pincode', 6)->nullable();
            $t->text('pickup_phone')->nullable();
            $t->timestamp('pickup_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('makers', fn (Blueprint $t) => $t->dropColumn([
            'pickup_name', 'pickup_address', 'pickup_landmark', 'pickup_city', 'pickup_district', 'pickup_state',
            'pickup_pincode', 'pickup_phone', 'pickup_updated_at',
        ]));
    }
};

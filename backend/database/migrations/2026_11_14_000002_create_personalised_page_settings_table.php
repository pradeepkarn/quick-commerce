<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The personalised lamps page's admin choices: which lamps lead, and a media library picture per slot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personalised_page_settings', function (Blueprint $table) {
            $table->id();
            $table->string('focus', 20)->default('baby');
            // slot => content_media id; a slot left out picks a lamp photo on its own
            $table->json('images')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personalised_page_settings');
    }
};

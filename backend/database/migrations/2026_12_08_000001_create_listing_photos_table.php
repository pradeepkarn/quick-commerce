<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('listing_id')->constrained('listings')->cascadeOnDelete();
            $table->string('path');
            $table->json('resized_widths')->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->foreignId('removed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['listing_id', 'removed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_photos');
    }
};

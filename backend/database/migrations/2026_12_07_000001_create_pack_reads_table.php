<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Snap to add: one row per AI read of pack photos (who, which model, tokens, cost, what it read)
        Schema::create('pack_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete(); // admin test reads
            $table->string('source', 20); // seller_app or admin_test
            $table->string('provider', 30);
            $table->string('model', 80);
            $table->string('status', 20); // read, failed
            $table->json('photo_paths')->nullable();
            $table->json('fields')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cost_micro_usd')->nullable();
            $table->string('error', 300)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['seller_profile_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pack_reads');
    }
};

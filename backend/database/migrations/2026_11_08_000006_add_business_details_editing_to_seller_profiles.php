<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/prompts/seller-snapshot.md, Part 2: admin unlocks a seller's business details for one change, every change is
 * recorded, and a new bank account can be marked verified without approving the seller again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->timestamp('details_edit_until')->nullable();
            $table->unsignedBigInteger('details_edit_allowed_by')->nullable();
            $table->timestamp('bank_verified_at')->nullable();
        });

        Schema::create('seller_profile_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained()->cascadeOnDelete();
            $table->string('field', 64);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('allowed_by_admin_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['seller_profile_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_profile_changes');

        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->dropColumn(['details_edit_until', 'details_edit_allowed_by', 'bank_verified_at']);
        });
    }
};

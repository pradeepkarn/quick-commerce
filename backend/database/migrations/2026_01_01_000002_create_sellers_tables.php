<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sellers (stores): their profile and KYC documents, and the log of changes to their business details.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('store_name');
            $table->string('store_slug')->unique();
            $table->string('legal_name', 191)->nullable();
            $table->string('business_type');
            $table->text('description')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('banner_path')->nullable();
            $table->string('support_email');
            $table->string('support_phone');
            $table->string('pickup_address_line1');
            $table->string('pickup_address_line2')->nullable();
            $table->string('pickup_city');
            $table->string('pickup_state');
            $table->string('pickup_postal_code');
            $table->string('pickup_country')->default('India');
            $table->text('pan');
            $table->text('gstin')->nullable();
            $table->string('bank_account_holder');
            $table->text('bank_account_number');
            $table->string('ifsc');
            $table->string('status')->default('draft');
            $table->unsignedTinyInteger('current_step')->default(1);
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('bank_updated_at')->nullable();
            $table->timestamp('declaration_accepted_at')->nullable();
            $table->timestamp('details_edit_until')->nullable();
            $table->unsignedBigInteger('details_edit_allowed_by')->nullable();
            $table->timestamp('bank_verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('seller_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->string('type');
            $table->string('path');
            $table->string('original_name');
            $table->timestamps();
        });

        Schema::create('seller_profile_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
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
        Schema::dropIfExists('seller_documents');
        Schema::dropIfExists('seller_profiles');
    }
};

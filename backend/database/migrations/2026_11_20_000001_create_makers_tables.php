<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Artisan makers A1 (docs/prompts/artisan-makers.md): makers without GST who supply Khilauna, and the proof of each
 * one's consent. Only new tables: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('makers', function (Blueprint $t) {
            $t->id();
            $t->string('status', 20)->default('lead')->index(); // lead, active, withdrawn
            $t->string('name', 120);
            $t->string('group_name', 160)->nullable();
            $t->string('mobile', 10)->unique();
            $t->string('alt_mobile', 10)->nullable();
            $t->string('email', 190)->nullable();
            $t->string('craft', 190);
            $t->string('district', 100)->nullable();
            $t->string('state', 60);
            $t->json('photos')->nullable(); // paths on the private disk
            $t->string('tax_model', 30)->nullable(); // unregistered_handmade, unregistered_local
            $t->boolean('is_artisan')->default(true);
            // For the first payment (A3); stored encrypted
            $t->text('pan')->nullable();
            $t->text('udyam_number')->nullable();
            $t->text('bank_account_holder')->nullable();
            $t->text('bank_account_number')->nullable();
            $t->text('bank_ifsc')->nullable();
            $t->text('address')->nullable();
            $t->string('pincode', 6)->nullable();
            $t->text('notes')->nullable();
            $t->string('source', 20); // web_form, admin
            $t->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->timestamps();
        });

        // Never edited: each consent given or withdrawn is a new row
        Schema::create('maker_consents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maker_id')->constrained('makers')->cascadeOnDelete();
            $t->string('action', 20); // given, withdrawn
            $t->string('channel', 20); // web_form, phone_call, visit, whatsapp, paper
            $t->string('wording_version', 20)->nullable();
            $t->string('language', 5)->nullable();
            $t->text('wording')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->string('proof_path')->nullable(); // photo of a signed form, private disk
            $t->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maker_consents');
        Schema::dropIfExists('makers');
    }
};

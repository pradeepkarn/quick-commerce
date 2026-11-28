<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketing email consent and the Brevo connection (docs/prompts/brevo.md, B1).
 */
return new class extends Migration
{
    public function up(): void
    {
        // The customer's answer: null at = never asked or answered
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('marketing_email')->default(false);
            $table->timestamp('marketing_email_at')->nullable();
        });

        // Visitors who signed up from the footer form (double opt-in)
        Schema::create('newsletter_subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('status', 20)->default('pending')->index(); // pending | subscribed | unsubscribed
            $table->string('confirm_token', 64)->nullable()->unique();
            $table->string('source', 30)->default('footer');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamps();
        });

        // Proof of consent: never edited
        Schema::create('marketing_consents', function (Blueprint $table) {
            $table->id();
            $table->string('email')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('action', 20); // opt_in | opt_out | pending | confirm
            $table->string('source', 30); // signup | checkout | settings | footer | brevo | admin
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Where each email stands in Brevo
        Schema::create('marketing_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('status', 20)->default('pending')->index(); // pending | synced | unsubscribed | failed
            $table->timestamp('synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamps();
        });

        Schema::create('marketing_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('customers_list_id')->nullable();
            $table->unsignedInteger('newsletter_list_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_settings');
        Schema::dropIfExists('marketing_contacts');
        Schema::dropIfExists('marketing_consents');
        Schema::dropIfExists('newsletter_subscribers');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['marketing_email', 'marketing_email_at']);
        });
    }
};

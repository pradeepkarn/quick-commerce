<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Artisan makers A4b (docs/prompts/artisan-makers.md): makers add their own products and set what they want to be
 * paid; admin sets the market price; payout changes after approval. Only new tables and new columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The gateway charges GST on its fee (owner, 2026-11-22): 2% + 18% of 2%
        Schema::table('maker_settings', function (Blueprint $t) {
            $t->decimal('gateway_gst_percent', 5, 2)->default(18);
        });

        // What the maker and Khilauna agreed they get for each piece (A4b); null for products linked by admin in A2
        Schema::table('maker_listings', function (Blueprint $t) {
            $t->unsignedInteger('agreed_payout_paise')->nullable();
        });

        Schema::create('maker_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maker_id')->constrained('makers')->cascadeOnDelete();
            // draft → submitted → changes_requested | priced → answered → approved | rejected
            $t->string('status', 20)->default('draft')->index();
            $t->string('title', 150)->nullable();
            $t->text('description')->nullable();
            $t->string('size', 100)->nullable();
            $t->string('material', 150)->nullable();
            $t->unsignedInteger('weight_grams')->nullable();
            $t->foreignId('vertical_id')->nullable()->constrained('verticals')->nullOnDelete();
            $t->unsignedSmallInteger('pieces_per_month')->nullable();
            $t->unsignedSmallInteger('days_to_make')->nullable();
            $t->timestamp('made_by_hand_declared_at')->nullable();
            $t->unsignedInteger('asked_payout_paise')->nullable();
            $t->json('photos')->nullable(); // paths on the private disk
            $t->timestamp('submitted_at')->nullable();
            // Admin's review
            $t->unsignedInteger('market_price_paise')->nullable();
            $t->text('review_note')->nullable();
            $t->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            // The maker's answer to the market price: market | own
            $t->string('maker_choice', 10)->nullable();
            $t->timestamp('answered_at')->nullable();
            // Approved: the product made from it
            $t->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $t->foreignId('maker_listing_id')->nullable()->constrained('maker_listings')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('maker_payout_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maker_listing_id')->constrained('maker_listings')->cascadeOnDelete();
            $t->foreignId('maker_id')->constrained('makers')->cascadeOnDelete();
            $t->unsignedInteger('old_payout_paise');
            $t->unsignedInteger('new_payout_paise');
            $t->unsignedInteger('old_price_paise');
            $t->unsignedInteger('new_price_paise');
            // applied (a lower payout, at once) | waiting (for the owner) | approved | declined
            $t->string('status', 10)->index();
            $t->foreignId('decided_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maker_payout_changes');
        Schema::dropIfExists('maker_submissions');
        Schema::table('maker_listings', fn (Blueprint $t) => $t->dropColumn('agreed_payout_paise'));
        Schema::table('maker_settings', fn (Blueprint $t) => $t->dropColumn('gateway_gst_percent'));
    }
};

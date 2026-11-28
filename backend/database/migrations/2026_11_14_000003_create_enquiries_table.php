<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk and corporate enquiries (docs/prompts/bulk-orders.md). The conversation is the linked support ticket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiries', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('occasion', 30);
            $table->string('company_name', 120)->nullable();
            $table->string('gstin', 15)->nullable();
            $table->boolean('needs_po')->default(false);
            // [{product_id, title}] picked from the shop
            $table->json('products')->nullable();
            $table->string('custom_design', 500)->nullable();
            $table->unsignedInteger('quantity');
            $table->string('personalisation', 20);
            $table->date('needed_by')->nullable();
            $table->string('delivery', 10);
            $table->unsignedInteger('delivery_count')->nullable();
            $table->string('delivery_cities', 200)->nullable();
            $table->unsignedInteger('budget_per_piece')->nullable();
            $table->string('packaging', 20);
            $table->text('notes')->nullable();
            // [{kind: logo|names|reference, path, name, mime, size}] on the private disk
            $table->json('files')->nullable();
            $table->string('status', 20)->default('new');
            // The support case holding the conversation (support_tickets.id is a ULID)
            $table->string('support_ticket_id', 26)->nullable()->index();
            $table->string('ticket_number', 30)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiries');
    }
};

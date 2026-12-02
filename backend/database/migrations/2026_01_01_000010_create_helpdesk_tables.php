<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Support tickets from customers and sellers, their messages, who has read them, and helpdesk settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('ticket_number', 20)->unique();
            $table->string('requester_type', 20)->default('customer');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('seller_profile_id')->nullable()->constrained('seller_profiles')->nullOnDelete();
            $table->string('requester_name', 120);
            $table->string('requester_email', 191);
            $table->string('category', 40);
            $table->string('subject', 150);
            $table->string('status', 20)->default('open');
            $table->string('priority', 20)->default('normal');
            $table->string('attention', 30)->nullable();
            $table->boolean('requester_unread')->default(false);
            $table->ulid('order_id')->nullable()->index();
            $table->string('order_number', 40)->nullable();
            $table->string('seller_order_id', 64)->nullable()->index();
            $table->foreignUlid('linked_ticket_id')->nullable()->constrained('support_tickets')->nullOnDelete();
            $table->foreignId('assigned_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('requester_activity_at')->nullable();
            $table->timestamp('reply_due_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['assigned_admin_id', 'status']);
            $table->index(['requester_type', 'status']);
            $table->index(['status', 'last_message_at']);
            $table->index(['status', 'reply_due_at']);
            $table->index(['user_id', 'requester_type', 'requester_unread']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('support_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('support_ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('author_type', 20);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('body');
            $table->boolean('is_internal')->default(false);
            $table->json('attachments')->nullable();
            $table->timestamps();
            $table->index(['support_ticket_id', 'id']);
        });

        Schema::create('support_ticket_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('support_ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->foreignId('admin_id')->constrained('admins')->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->index(['admin_id', 'read_at']);
            $table->unique(['support_ticket_id', 'admin_id']);
        });

        Schema::create('helpdesk_settings', function (Blueprint $table) {
            $table->id();
            $table->string('grievance_name', 120)->nullable();
            $table->string('grievance_designation', 120)->nullable();
            $table->string('grievance_email', 191)->nullable();
            $table->string('grievance_phone', 30)->nullable();
            $table->text('grievance_address')->nullable();
            $table->string('grievance_hours', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('helpdesk_settings');
        Schema::dropIfExists('support_ticket_reads');
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
    }
};

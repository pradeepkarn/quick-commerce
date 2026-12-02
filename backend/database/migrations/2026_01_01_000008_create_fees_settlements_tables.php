<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketplace fees, what each seller is owed per order, their ledger, weekly payouts and the platform's fee
 * invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 20)->default('draft')->index();
            $table->timestamp('effective_from')->nullable()->index();
            $table->timestamp('effective_to')->nullable()->index();
            $table->decimal('gst_rate', 5, 2)->default(18.00);
            $table->decimal('tcs_rate', 5, 2)->default(0.50);
            $table->decimal('tds_standard_rate', 5, 2)->default(0.10);
            $table->decimal('tds_no_pan_rate', 5, 2)->default(5.00);
            $table->unsignedInteger('default_weight_grams')->default(500);
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->unsignedBigInteger('updated_by_id')->nullable();
            $table->timestamps();
        });

        Schema::create('fee_commission_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_schedule_id')->constrained('fee_schedules')->cascadeOnDelete();
            $table->unsignedBigInteger('vertical_id')->nullable()->index();
            $table->unsignedBigInteger('min_price');
            $table->unsignedBigInteger('max_price')->nullable();
            $table->unsignedInteger('rate_bps');
            $table->timestamps();
            $table->index(['fee_schedule_id', 'vertical_id', 'min_price'], 'fee_comm_sched_vert_min_idx');
        });

        Schema::create('fee_closing_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_schedule_id')->constrained('fee_schedules')->cascadeOnDelete();
            $table->unsignedBigInteger('min_price');
            $table->unsignedBigInteger('max_price')->nullable();
            $table->unsignedBigInteger('fee_amount');
            $table->timestamps();
            $table->index(['fee_schedule_id', 'min_price'], 'fee_close_sched_min_idx');
        });

        Schema::create('fee_shipping_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_schedule_id')->constrained('fee_schedules')->cascadeOnDelete();
            $table->unsignedInteger('min_weight_grams');
            $table->unsignedInteger('max_weight_grams')->nullable();
            $table->string('zone', 20);
            $table->unsignedBigInteger('fee_amount');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->index(['fee_schedule_id', 'zone', 'min_weight_grams'], 'fee_ship_sched_zone_weight_idx');
        });

        Schema::create('fee_collection_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_schedule_id')->constrained('fee_schedules')->cascadeOnDelete();
            $table->string('payment_method', 30);
            $table->unsignedInteger('rate_bps')->default(0);
            $table->unsignedBigInteger('fee_amount')->default(0);
            $table->timestamps();
            $table->index(['fee_schedule_id', 'payment_method'], 'fee_collect_sched_method_idx');
        });

        Schema::create('seller_order_settlements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('seller_order_id')->index();
            $table->string('kind', 20)->default('order');
            $table->string('reference_id', 64)->default('');
            $table->string('order_id')->index();
            $table->unsignedBigInteger('seller_profile_id')->index();
            $table->unsignedBigInteger('gross_amount');
            $table->unsignedBigInteger('total_deductions');
            $table->bigInteger('net_payout');
            $table->unsignedBigInteger('claimable_credits');
            $table->string('status', 30)->default('pending')->index();
            $table->boolean('is_partial_delivery_hold')->default(false);
            $table->boolean('is_return_hold')->default(false);
            $table->unsignedSmallInteger('return_window_days')->default(7);
            $table->timestamp('hold_until')->nullable()->index();
            $table->ulid('payout_id')->nullable()->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['seller_order_id', 'kind', 'reference_id'], 'seller_order_settlements_order_kind_reference_unique');
            $table->index(['seller_profile_id', 'status']);
            $table->index(['status', 'hold_until']);
        });

        Schema::create('seller_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_profile_id')->index();
            $table->string('seller_order_id')->nullable()->index();
            $table->unsignedBigInteger('order_item_id')->nullable()->index();
            $table->ulid('payout_id')->nullable()->index();
            $table->string('type', 30)->index();
            $table->bigInteger('amount');
            $table->string('description');
            $table->string('source_key')->unique();
            $table->timestamp('created_at')->index();
            $table->index(['seller_profile_id', 'created_at']);
        });

        Schema::create('seller_payout_batches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('batch_number')->unique();
            $table->date('cutoff_date')->index();
            $table->string('status', 30)->default('draft')->index();
            $table->unsignedInteger('total_sellers_count')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->timestamps();
        });

        Schema::create('seller_payouts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('payout_batch_id')->constrained('seller_payout_batches')->cascadeOnDelete();
            $table->unsignedBigInteger('seller_profile_id')->index();
            $table->unsignedBigInteger('gross_settlement_amount');
            $table->unsignedBigInteger('carried_balance_deduction')->default(0);
            $table->unsignedBigInteger('net_amount');
            $table->string('status', 30)->default('draft')->index();
            $table->string('bank_account_holder');
            $table->string('bank_account_number_masked');
            $table->string('bank_ifsc', 20);
            $table->string('bank_fingerprint', 100);
            $table->string('utr', 100)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->unsignedBigInteger('paid_by_admin_id')->nullable();
            $table->timestamps();
            $table->index(['seller_profile_id', 'status']);
        });

        Schema::create('seller_fee_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 16)->unique();
            $table->string('financial_year', 4);
            $table->char('period', 7);
            $table->date('invoice_date');
            $table->unsignedBigInteger('seller_profile_id')->index();
            $table->json('supplier');
            $table->json('recipient');
            $table->string('place_of_supply', 60);
            $table->boolean('is_inter_state');
            $table->json('lines');
            $table->bigInteger('taxable_paise');
            $table->bigInteger('gst_paise');
            $table->bigInteger('total_paise');
            $table->bigInteger('ledger_gst_paise');
            $table->timestamps();
            $table->unique(['seller_profile_id', 'period']);
        });

        Schema::create('fee_invoice_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('financial_year', 4)->unique();
            $table->unsignedInteger('last_sequence')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_invoice_sequences');
        Schema::dropIfExists('seller_fee_invoices');
        Schema::dropIfExists('seller_payouts');
        Schema::dropIfExists('seller_payout_batches');
        Schema::dropIfExists('seller_ledger_entries');
        Schema::dropIfExists('seller_order_settlements');
        Schema::dropIfExists('fee_collection_rules');
        Schema::dropIfExists('fee_shipping_slabs');
        Schema::dropIfExists('fee_closing_slabs');
        Schema::dropIfExists('fee_commission_slabs');
        Schema::dropIfExists('fee_schedules');
    }
};

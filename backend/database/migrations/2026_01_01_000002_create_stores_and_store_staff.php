<?php

use App\Stores\Enums\DeliveryMode;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Services\StoreSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->string('fssai_licence', 20)->nullable();
            $table->json('branding')->nullable();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('merchant_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('address_line1');
            $table->string('address_line2')->nullable();
            $table->string('city', 100);
            $table->string('state', 100);
            $table->string('postal_code', 6);
            $table->decimal('lat', 9, 6);
            $table->decimal('lng', 9, 6);
            $table->unsignedInteger('delivery_radius_m');
            $table->json('opening_hours');
            $table->boolean('is_open')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->unsignedInteger('min_order_paise')->default(0);
            $table->unsignedInteger('delivery_fee_paise')->default(StoreSettings::DELIVERY_FEE);
            $table->unsignedInteger('free_delivery_from_paise')->nullable()->default(StoreSettings::FREE_DELIVERY_FROM);
            $table->unsignedInteger('small_cart_fee_paise')->default(StoreSettings::SMALL_CART_FEE);
            $table->unsignedInteger('small_cart_below_paise')->nullable()->default(StoreSettings::SMALL_CART_BELOW);
            $table->unsignedInteger('handling_fee_paise')->default(StoreSettings::HANDLING_FEE);
            $table->unsignedSmallInteger('avg_prep_minutes');
            $table->enum('delivery_mode', array_column(DeliveryMode::cases(), 'value'))->default(DeliveryMode::PlatformPool->value);
            $table->timestamps();
            $table->unique(['id', 'merchant_id']);
            $table->index('merchant_id');
        });

        Schema::create('store_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('role', array_column(StoreStaffRole::cases(), 'value'));
            $table->timestamps();
            $table->unique(['store_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_staff');
        Schema::dropIfExists('stores');
        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->dropColumn(['fssai_licence', 'branding']);
        });
    }
};

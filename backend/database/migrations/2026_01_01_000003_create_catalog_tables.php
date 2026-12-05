<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The catalog: categories, verticals and their attributes, brands, products and sizes, photos, what each seller
 * sells (listings, offers, price changes, declarations) and the search index.
 */
return new class extends Migration
{
    private const LISTING_CHECKS = [
        'check_listings_mrp' => 'mrp > 0',
        'check_listings_selling_price' => 'selling_price > 0',
        'check_listings_price_le_mrp' => 'selling_price <= mrp',
        'check_listings_stock' => 'stock >= 0',
    ];

    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->index(['parent_id', 'sort_order']);
        });

        Schema::create('verticals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->string('hsn_code', 20);
            $table->decimal('gst_rate', 5, 2)->default(18.00);
            $table->boolean('is_returnable')->default(true);
            $table->unsignedSmallInteger('return_window_days')->nullable();
            $table->boolean('requires_bis')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_heavy')->default(false);
            $table->boolean('requires_fssai')->default(false);
            $table->timestamps();
            $table->index(['category_id', 'is_active']);
        });

        Schema::create('vertical_attributes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vertical_id')->constrained('verticals')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('code', 50);
            $table->string('type', 20);
            $table->json('options')->nullable();
            $table->string('unit', 20)->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_variant')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('group', 60)->nullable();
            $table->string('help', 200)->nullable();
            $table->timestamps();
            $table->unique(['vertical_id', 'code']);
            $table->index(['vertical_id', 'is_variant']);
            $table->index(['vertical_id', 'sort_order']);
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->string('logo_path')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('requested_by')->nullable()->constrained('seller_profiles')->nullOnDelete();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vertical_id')->constrained('verticals')->restrictOnDelete();
            $table->foreignId('brand_id')->constrained('brands')->restrictOnDelete();
            $table->string('title');
            $table->string('slug');
            $table->text('description');
            $table->json('highlights')->nullable();
            $table->json('specs')->nullable();
            $table->string('generic_name', 120)->nullable();
            $table->decimal('net_quantity', 10, 3)->nullable();
            $table->string('net_quantity_unit', 10)->nullable();
            $table->foreignId('created_by')->nullable()->index()->constrained('seller_profiles')->nullOnDelete();
            $table->string('qc_status', 20)->default('draft')->index();
            $table->text('qc_notes')->nullable();
            $table->unsignedBigInteger('buy_box_listing_id')->nullable();
            $table->unsignedInteger('min_price')->nullable()->index();
            $table->unsignedInteger('buy_box_mrp')->nullable();
            $table->unsignedTinyInteger('discount_percent')->default(0)->index();
            $table->boolean('in_stock')->default(false)->index();
            $table->boolean('needs_update')->default(false)->index();
            $table->json('needs_update_reason')->nullable();
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->json('pending_changes')->nullable();
            $table->boolean('edit_pending')->default(false);
            $table->string('edit_rejected_reason', 1000)->nullable();
            $table->string('food_mark', 10)->nullable();
            $table->timestamps();
            $table->index(['brand_id', 'qc_status']);
            $table->index(['vertical_id', 'qc_status']);
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('upid', 20)->unique();
            $table->string('variant_key');
            $table->json('variant_attributes');
            $table->json('attribute_snapshot')->nullable();
            $table->string('barcode', 50)->nullable()->unique();
            $table->decimal('weight', 8, 2)->nullable();
            $table->json('dimensions')->nullable();
            $table->string('qc_status', 20)->default('draft')->index();
            $table->text('qc_notes')->nullable();
            $table->decimal('net_quantity', 12, 3)->nullable();
            $table->string('net_quantity_unit', 10)->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['product_id', 'qc_status']);
            $table->unique(['product_id', 'variant_key']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->json('resized_widths')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->string('status', 20)->default('live')->index();
            $table->timestamps();
            $table->index(['product_id', 'sort_order']);
            $table->index(['product_variant_id', 'sort_order']);
        });

        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->ulid('store_id');
            $table->foreign(['store_id', 'seller_profile_id'])->references(['id', 'merchant_id'])->on('stores');
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->string('sku', 100);
            $table->unsignedInteger('mrp');
            $table->unsignedInteger('selling_price');
            $table->unsignedInteger('stock')->default(0);
            $table->string('status', 20)->default('draft');
            $table->timestamp('paused_at')->nullable();
            $table->string('shelf')->nullable();
            $table->unsignedInteger('settlement_paise')->nullable();
            $table->unsignedInteger('price_shipping_paise')->nullable();
            $table->unsignedSmallInteger('max_per_order')->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['product_variant_id', 'status']);
            $table->unique(['store_id', 'product_variant_id']);
            $table->unique(['store_id', 'sku']);
            $table->index(['store_id', 'status']);
            $table->index(['seller_profile_id', 'status']);
        });

        Schema::create('product_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->index()->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->string('seller_sku', 100)->nullable();
            $table->decimal('mrp', 12, 2);
            $table->decimal('price', 12, 2);
            $table->unsignedInteger('stock')->default(0);
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['seller_id', 'product_id', 'variant_id'], 'offers_seller_product_variant_unique');
            $table->index(['product_id', 'status']);
        });

        Schema::create('listing_price_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('listing_id')->index();
            $table->unsignedInteger('old_price_paise');
            $table->unsignedInteger('new_price_paise');
            $table->unsignedInteger('settlement_paise')->nullable();
            $table->unsignedInteger('shipping_paise')->nullable();
            $table->string('source', 20);
            $table->string('note')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('seller_product_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profiles')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->char('country_of_origin', 2)->index();
            $table->string('manufacturer_name', 150);
            $table->string('manufacturer_address', 500);
            $table->string('packer_name', 150)->nullable();
            $table->string('packer_address', 500)->nullable();
            $table->string('importer_name', 150)->nullable();
            $table->string('importer_address', 500)->nullable();
            $table->string('consumer_care', 500);
            $table->string('bis_licence', 60)->nullable();
            $table->timestamp('declared_at');
            $table->string('fssai_licence', 20)->nullable();
            $table->timestamps();
            $table->unique(['seller_profile_id', 'product_id']);
        });

        Schema::create('search_documents', function (Blueprint $table) {
            $table->foreignId('product_id')->primary()->constrained('products')->cascadeOnDelete();
            $table->string('title');
            $table->text('keywords');
            $table->boolean('in_stock')->default(false)->index();
            $table->json('document');
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreign('buy_box_listing_id')->references('id')->on('listings')->nullOnDelete();
        });

        // Prices and stock can never go negative or a sale price above MRP (SQLite cannot add checks to a table)
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            foreach (self::LISTING_CHECKS as $name => $check) {
                DB::statement("ALTER TABLE listings ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign('products_buy_box_listing_id_foreign');
        });
        Schema::dropIfExists('search_documents');
        Schema::dropIfExists('seller_product_declarations');
        Schema::dropIfExists('listing_price_changes');
        Schema::dropIfExists('product_offers');
        Schema::dropIfExists('listings');
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
        Schema::dropIfExists('brands');
        Schema::dropIfExists('vertical_attributes');
        Schema::dropIfExists('verticals');
        Schema::dropIfExists('categories');
    }
};

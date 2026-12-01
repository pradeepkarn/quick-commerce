<?php

use App\Console\Commands\CatalogAuditCommand;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Services\UpidGenerator;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\SellerSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');

    // Create default dummy placeholder SVG
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"><rect width="400" height="400" fill="#eee"/></svg>';
    Storage::disk('public')->put('products/placeholder.svg', $svg);
});

test('buy box calculation prefers cheapest in-stock listing over cheaper out-of-stock listing', function () {
    $user1 = User::factory()->create();
    $seller1 = SellerProfile::factory()->create(['user_id' => $user1->id, 'status' => SellerStatus::Approved]);
    $user2 = User::factory()->create();
    $seller2 = SellerProfile::factory()->create(['user_id' => $user2->id, 'status' => SellerStatus::Approved]);

    $brand = Brand::create(['name' => 'Hasbro', 'slug' => 'hasbro', 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Games', 'slug' => 'games']);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Board Game', 'slug' => 'board-game', 'hsn_code' => '9504', 'gst_rate' => 12]);

    $product = Product::create([
        'vertical_id' => $vert->id,
        'brand_id' => $brand->id,
        'title' => 'Monopoly Empire Game',
        'slug' => 'monopoly-empire-game',
        'description' => 'Board game',
        'qc_status' => ProductQcStatus::Approved,
    ]);

    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => ['edition' => 'standard'],
        'qc_status' => VariantQcStatus::Approved,
    ]);

    // Listing 1: Cheaper but OUT OF STOCK (₹800, stock 0)
    $listingOos = Listing::create([
        'seller_profile_id' => $seller1->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-CHEAP-OOS',
        'mrp' => 200000,
        'selling_price' => 80000,
        'stock' => 0,
        'status' => ListingStatus::Active,
    ]);

    // Listing 2: More expensive but IN STOCK (₹1,200, stock 5)
    $listingInStock = Listing::create([
        'seller_profile_id' => $seller2->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-EXP-INSTOCK',
        'mrp' => 200000,
        'selling_price' => 120000,
        'stock' => 5,
        'status' => ListingStatus::Active,
    ]);

    $product->refresh();
    expect($product->buy_box_listing_id)->toBe($listingInStock->id)
        ->and($product->min_price)->toBe(120000)
        ->and($product->in_stock)->toBeTrue();

    // When Listing 2 also goes out of stock, buy box falls back to the cheapest active listing (Listing 1)
    $listingInStock->update(['stock' => 0]);
    $product->refresh();
    expect($product->buy_box_listing_id)->toBe($listingOos->id)
        ->and($product->min_price)->toBe(80000)
        ->and($product->in_stock)->toBeFalse();
});

test('seeding database with CatalogSeeder and ProductSeeder passes catalog audit with 0 violations', function () {
    $this->seed(SellerSeeder::class);
    $this->seed(CatalogSeeder::class);
    $this->seed(ProductSeeder::class);

    $this->artisan(CatalogAuditCommand::class)
        ->expectsOutputToContain('All catalog integrity checks PASSED with 0 violations.')
        ->assertExitCode(0);
});

<?php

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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** A product type in this category with one product on sale (approved, on a live listing). */
function navOnSale(Category $category): Product
{
    $vertical = Vertical::create(['category_id' => $category->id, 'name' => 'Type '.Str::random(4), 'slug' => 'type-'.Str::random(8), 'hsn_code' => '9503', 'gst_rate' => 5, 'is_active' => true]);
    $brand = Brand::firstOrCreate(['slug' => 'nav-brand'], ['name' => 'Nav Brand', 'status' => BrandStatus::Approved]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
    $product = Product::create(['vertical_id' => $vertical->id, 'brand_id' => $brand->id, 'title' => 'Item '.Str::random(5), 'slug' => 'item-'.Str::random(8), 'description' => 'x', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.Str::random(6), 'mrp' => 50000, 'selling_price' => 40000, 'stock' => 3, 'status' => ListingStatus::Active]);
    $product->forceFill(['buy_box_listing_id' => $listing->id])->save();

    return $product;
}

/*
| The shop header links to All Products only (category links wait for the mega menu); the list of top categories
| from Admin → Categories is still worked out, and a link to a category that does not exist does not title the
| product list with that word.
*/

beforeEach(fn () => Cache::forget(Category::NAV_CACHE_KEY));

test('the page loading bar uses the brand coral', function () {
    expect(config('livewire.navigate.progress_bar_color'))->toBe('#FE6448')
        ->and(config('livewire.navigate.show_progress_bar'))->toBeTrue();
});

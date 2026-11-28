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

test('the header links to All Products only, and the top categories list follows admin order and changes', function () {
    $toys = Category::create(['name' => 'Toys and Party Supplies', 'slug' => 'toys-and-party-supplies', 'sort_order' => 2, 'is_active' => true]);
    $homeDecor = Category::create(['name' => 'Home Decor', 'slug' => 'home-decor', 'sort_order' => 1, 'is_active' => true]);
    Category::create(['name' => 'Hidden Shelf', 'slug' => 'hidden-shelf', 'sort_order' => 3, 'is_active' => false]);
    $wall = Category::create(['name' => 'Wall Decor', 'slug' => 'wall-decor', 'parent_id' => $toys->id, 'is_active' => true]);
    // Nothing on sale anywhere inside it: not in the header
    Category::create(['name' => 'Home and Office', 'slug' => 'home-and-office', 'sort_order' => 0, 'is_active' => true]);
    navOnSale($homeDecor);
    navOnSale($wall); // a product deep inside a top category counts for it

    $this->get(route('home'))->assertOk()
        ->assertSee('All Products')
        ->assertDontSee('data-test="nav-category"', false);

    // Hidden, empty and unknown categories are left out of the list
    expect(array_column(Category::navCategories(), 'name'))->toBe(['Home Decor', 'Toys and Party Supplies']);

    $toys->update(['name' => 'Toys & Games']);
    expect(array_column(Category::navCategories(), 'name'))->toBe(['Home Decor', 'Toys & Games']);
});

test('a link to a category or type that does not exist shows all products, not that word as a heading', function () {
    Category::create(['name' => 'Home Decor', 'slug' => 'home-decor', 'is_active' => true]);

    $this->get(route('products.index', ['category' => 'electronics']))->assertOk()
        ->assertDontSee('Category: Electronics')
        ->assertDontSee('>Electronics<', false);

    $this->get(route('products.index', ['vertical' => 'no-such-type']))->assertOk()
        ->assertDontSee('no-such-type');

    // A real category still filters as before
    $this->get(route('products.index', ['category' => 'home-decor']))->assertOk()->assertSee('Category: Home Decor');
});

test('the page loading bar uses the brand coral', function () {
    expect(config('livewire.navigate.progress_bar_color'))->toBe('#FE6448')
        ->and(config('livewire.navigate.show_progress_bar'))->toBeTrue();
});

test('the product list shows the category name exactly as written in admin', function () {
    Category::create(['name' => 'Toys and Party Supplies', 'slug' => 'toys-and-party-supplies', 'is_active' => true]);

    $this->get(route('products.index', ['category' => 'toys-and-party-supplies']))->assertOk()
        ->assertSee('Toys and Party Supplies')
        ->assertDontSee('Toys And Party Supplies');
});

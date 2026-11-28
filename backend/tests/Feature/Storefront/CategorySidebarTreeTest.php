<?php

use App\Catalog\Support\CategoryLandings;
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
use Illuminate\Support\Str;

/** A product on sale (approved, with a live buy-box listing) of this product type. */
function onSaleIn(Vertical $vertical): Product
{
    $brand = Brand::firstOrCreate(['slug' => 'tree-brand'], ['name' => 'Tree Brand', 'status' => BrandStatus::Approved]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
    $product = Product::create(['vertical_id' => $vertical->id, 'brand_id' => $brand->id, 'title' => 'Item '.Str::random(5), 'slug' => 'item-'.Str::random(8), 'description' => 'x', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.Str::random(6), 'mrp' => 50000, 'selling_price' => 40000, 'stock' => 3, 'status' => ListingStatus::Active]);
    $product->forceFill(['buy_box_listing_id' => $listing->id, 'min_price' => 40000, 'in_stock' => true])->save();

    return $product;
}

/*
| The product list sidebar shows the category tree at any depth, as built in Admin → Categories, with the product
| types where they live (here shaped like the live shop's Home Decor branch).
*/

beforeEach(function () {
    $this->homeDecor = Category::create(['name' => 'Home Decor', 'slug' => 'home-decor', 'is_active' => true, 'sort_order' => 1]);
    $lamps = Category::create(['name' => 'Lights and Lamps', 'slug' => 'lights-and-lamps', 'parent_id' => $this->homeDecor->id, 'is_active' => true]);
    $stickersAndWallpapers = Category::create(['name' => 'Stickers & Wallpapers', 'slug' => 'stickers-wallpapers', 'parent_id' => $this->homeDecor->id, 'is_active' => true]);
    $stickers = Category::create(['name' => 'Stickers', 'slug' => 'stickers', 'parent_id' => $stickersAndWallpapers->id, 'is_active' => true]);
    $mirror = Category::create(['name' => 'Mirror Sticker Stickers', 'slug' => 'mirror-sticker-stickers', 'parent_id' => $stickers->id, 'is_active' => true]);
    Category::create(['name' => 'Switched Off Shelf', 'slug' => 'switched-off-shelf', 'parent_id' => $stickers->id, 'is_active' => false]);
    Category::create(['name' => 'Toys and Party Supplies', 'slug' => 'toys-and-party-supplies', 'is_active' => true, 'sort_order' => 2]);

    $this->lampsType = Vertical::create(['category_id' => $lamps->id, 'name' => 'Table Lamps', 'slug' => 'table-lamps', 'hsn_code' => '9405', 'gst_rate' => 18, 'is_active' => true]);
    $stickerType = Vertical::create(['category_id' => $mirror->id, 'name' => 'Acrylic Plastic Stickers', 'slug' => 'acrylic-plastic-stickers', 'hsn_code' => '3919', 'gst_rate' => 18, 'is_active' => true]);
    onSaleIn($this->lampsType);
    onSaleIn($stickerType);
    Vertical::create(['category_id' => $mirror->id, 'name' => 'Old Sticker Type', 'slug' => 'old-sticker-type', 'hsn_code' => '3919', 'gst_rate' => 18, 'is_active' => false]);
});

test('with nothing chosen, the top categories show their sub-categories', function () {
    $this->get(route('products.index'))->assertOk()
        ->assertSeeInOrder(['Home Decor', 'Lights and Lamps', 'Stickers &amp; Wallpapers'], false)
        ->assertDontSee('Switched Off Shelf');
});

test('inside a deep category, the whole branch opens down to its product types', function () {
    $this->get(route('products.index', ['category' => 'mirror-sticker-stickers']))->assertOk()
        ->assertSeeInOrder(['Home Decor', 'Stickers &amp; Wallpapers', 'Stickers', 'Mirror Sticker Stickers', 'Acrylic Plastic Stickers'], false)
        ->assertDontSee('Old Sticker Type')
        ->assertDontSee('Switched Off Shelf');
});

test('choosing a product type opens the branch it belongs to', function () {
    $this->get(route('products.index', ['vertical' => 'acrylic-plastic-stickers']))->assertOk()
        ->assertSeeInOrder(['Stickers &amp; Wallpapers', 'Stickers', 'Mirror Sticker Stickers', 'Acrylic Plastic Stickers'], false);

    // Table Lamps has a landing address (CategoryLandings); the tree opens the same way there
    $this->get(CategoryLandings::verticalUrl('table-lamps'))->assertOk()
        ->assertSeeInOrder(['Home Decor', 'Lights and Lamps', 'Table Lamps'], false);
});

test('the tree follows admin: a new sub-category and type show at once', function () {
    $wall = Category::create(['name' => 'Wall Decor', 'slug' => 'wall-decor', 'parent_id' => $this->homeDecor->id, 'is_active' => true]);
    onSaleIn(Vertical::create(['category_id' => $wall->id, 'name' => 'Wall Hangings', 'slug' => 'wall-hangings', 'hsn_code' => '4420', 'gst_rate' => 18, 'is_active' => true]));

    $this->get(route('products.index', ['category' => 'wall-decor']))->assertOk()
        ->assertSeeInOrder(['Home Decor', 'Wall Decor', 'Wall Hangings'], false);
});

test('categories and product types with nothing on sale are not shown, on desktop or in the phone panel', function () {
    $toys = Category::where('slug', 'toys-and-party-supplies')->first();
    $toyShelf = Category::create(['name' => 'Toys', 'slug' => 'toys', 'parent_id' => $toys->id, 'is_active' => true]);
    Vertical::create(['category_id' => $toyShelf->id, 'name' => 'Baby Rattle', 'slug' => 'baby-rattle', 'hsn_code' => '9503', 'gst_rate' => 5, 'is_active' => true]);
    Vertical::create(['category_id' => $this->lampsType->category_id, 'name' => 'Floor Lamps', 'slug' => 'floor-lamps', 'hsn_code' => '9405', 'gst_rate' => 18, 'is_active' => true]);

    // A draft (not approved) does not count
    $draft = onSaleIn(Vertical::where('slug', 'baby-rattle')->first());
    $draft->update(['qc_status' => ProductQcStatus::Draft]);

    $html = $this->get(route('products.index', ['category' => 'lights-and-lamps']))->assertOk()->getContent();
    // Names on the sidebar's (and phone panel's) own buttons, not the header
    preg_match_all('/data-test="sidebar-(?:category|vertical)"[^>]*>\s*(?:<span>)?([^<]+)/', $html, $desktop);
    preg_match_all('/x-on:click="pick(?:Category|Vertical)\([^)]*\)"[^>]*>\s*([^<]+)/', $html, $mobile);
    $desktop = array_map('trim', $desktop[1]);
    $mobile = array_map('trim', $mobile[1]);

    expect($desktop)->toContain('Table Lamps')->not->toContain('Floor Lamps')->not->toContain('Toys and Party Supplies')->not->toContain('Baby Rattle')
        ->and($mobile)->toContain('Table Lamps')->not->toContain('Floor Lamps')->not->toContain('Toys and Party Supplies')->not->toContain('Baby Rattle');

    // Chosen by the shopper (an old link), an empty type still shows where it lives, so the filter makes sense
    $this->get(route('products.index', ['vertical' => 'baby-rattle']))->assertOk()
        ->assertSeeInOrder(['Toys and Party Supplies', 'Toys', 'Baby Rattle'], false);
});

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
use App\Wishlist\WishlistItem;
use App\Wishlist\WishlistService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/*
| Wishlist and product sharing (docs/prompts/wishlist-share.md).
*/

beforeEach(function () {
    $this->vertical = Vertical::create(['category_id' => Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid(), 'is_active' => true])->id, 'name' => 'Rattles', 'slug' => 'rattles-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 5, 'is_active' => true]);
    $this->brand = Brand::create(['name' => 'ToyCo', 'slug' => 'toyco-'.uniqid(), 'status' => BrandStatus::Approved]);
    $this->seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
});

function wishProduct(string $title, bool $onSale = true): Product
{
    $t = test();
    $product = Product::create(['vertical_id' => $t->vertical->id, 'brand_id' => $t->brand->id, 'title' => $title, 'slug' => Str::slug($title).'-'.uniqid(), 'description' => 'A nice toy.', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $t->seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(), 'mrp' => 50000, 'selling_price' => 40000, 'stock' => 3, 'status' => ListingStatus::Active]);
    $product->forceFill(['buy_box_listing_id' => $listing->id, 'min_price' => 40000, 'in_stock' => true])->save();
    if (! $onSale) {
        // Taken off sale the way the shop defines it: no longer approved
        $product->forceFill(['qc_status' => ProductQcStatus::Rejected])->save();
    }

    return $product->fresh();
}

test('a guest saves and removes products; the list lives in the session', function () {
    $rattle = wishProduct('Wooden Rattle');

    $this->postJson(route('wishlist.toggle', $rattle))->assertOk()->assertJson(['saved' => true, 'count' => 1]);
    expect(app(WishlistService::class)->ids())->toBe([$rattle->id])
        ->and(WishlistItem::count())->toBe(0);

    $this->postJson(route('wishlist.toggle', $rattle))->assertOk()->assertJson(['saved' => false, 'count' => 0]);
});

test('a signed-in customer saves to the database, once per product', function () {
    $customer = User::factory()->create();
    $rattle = wishProduct('Wooden Rattle');

    $this->actingAs($customer)->postJson(route('wishlist.toggle', $rattle))->assertOk()->assertJson(['saved' => true]);
    app(WishlistService::class)->add($rattle->id);

    expect(WishlistItem::where('user_id', $customer->id)->count())->toBe(1);
});

test('signing in moves the guest list into the account without adding a product twice', function () {
    $customer = User::factory()->create();
    [$a, $b, $c] = [wishProduct('Rattle A'), wishProduct('Rattle B'), wishProduct('Rattle C')];
    WishlistItem::create(['user_id' => $customer->id, 'product_id' => $b->id]);

    $wishlist = app(WishlistService::class);
    $wishlist->add($a->id);
    $wishlist->add($b->id);
    $wishlist->add($c->id);
    expect(session(WishlistService::SESSION_KEY))->toHaveCount(3);

    Auth::guard('web')->login($customer); // fires the Login event, as every way of signing in does

    expect(WishlistItem::where('user_id', $customer->id)->pluck('product_id')->sort()->values()->all())->toBe([$a->id, $b->id, $c->id])
        ->and(WishlistItem::where('user_id', $customer->id)->where('product_id', $b->id)->count())->toBe(1)
        ->and(session(WishlistService::SESSION_KEY))->toBeNull();

    // Signing in again does not change anything
    Auth::guard('web')->logout();
    Auth::guard('web')->login($customer);
    expect(WishlistItem::where('user_id', $customer->id)->count())->toBe(3);
});

test('only products the shop shows can be saved, but a saved one can always be removed', function () {
    $draft = wishProduct('Draft Rattle');
    $draft->update(['qc_status' => ProductQcStatus::Draft]);

    $this->postJson(route('wishlist.toggle', $draft))->assertNotFound();

    session()->put(WishlistService::SESSION_KEY, [$draft->id => time()]);
    $this->postJson(route('wishlist.toggle', $draft))->assertOk()->assertJson(['saved' => false]);
});

test('the wishlist page lists saved products, newest first, and keeps ones no longer on sale apart', function () {
    $customer = User::factory()->create();
    $older = wishProduct('Older Rattle');
    $newer = wishProduct('Newer Rattle');
    $gone = wishProduct('Sold Out Kite', onSale: false);
    WishlistItem::create(['user_id' => $customer->id, 'product_id' => $older->id])->forceFill(['created_at' => now()->subDay()])->save();
    WishlistItem::create(['user_id' => $customer->id, 'product_id' => $newer->id]);
    WishlistItem::create(['user_id' => $customer->id, 'product_id' => $gone->id]);

    $this->actingAs($customer)->get(route('wishlist'))->assertOk()
        ->assertSeeInOrder(['Newer Rattle', 'Older Rattle', 'Not available right now', 'Sold Out Kite']);

    // The page carries the saved list for the hearts and header count
    $this->actingAs($customer)->get(route('home'))->assertOk()
        ->assertSee('id="kh-wishlist"', false)
        ->assertSee('data-test="header-wishlist"', false);

    // A guest with nothing saved
    Auth::guard('web')->logout();
    $this->get(route('wishlist'))->assertOk()->assertSee('Your wishlist is empty');
});

test('product cards and the product page have a heart, and the page has share links with their source', function () {
    $rattle = wishProduct('Wooden Rattle');
    $url = route('product.show', ['slug' => $rattle->slug, 'upid' => $rattle->variants->first()->upid]);

    $this->get($url)->assertOk()
        ->assertSee('data-test="wishlist-heart"', false)
        ->assertSee('data-test="share-button"', false)
        ->assertSee('https://wa.me/?text=', false)
        ->assertSee(rawurlencode($url.'?utm_source=share&utm_medium=whatsapp'), false)
        ->assertSee('data-test="share-copy"', false);

    $this->get(route('products.index'))->assertOk()->assertSee('data-test="wishlist-heart"', false);
});

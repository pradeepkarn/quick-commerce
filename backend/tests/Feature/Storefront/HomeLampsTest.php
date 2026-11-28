<?php

use App\Catalog\Services\HomeFocus;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Services\UpidGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| The home page markets acrylic LED lamps (docs/prompts/home-lamps.md), with collections worked out from the
| products on sale.
*/

beforeEach(function () {
    Cache::flush();
    $this->lamps = Vertical::create(['category_id' => Category::create(['name' => 'Home Decor', 'slug' => 'home-decor', 'is_active' => true])->id, 'name' => 'Table Lamps', 'slug' => 'table-lamps', 'hsn_code' => '9405', 'gst_rate' => 18, 'is_active' => true]);
    $this->brand = Brand::create(['name' => 'Giftkidukan', 'slug' => 'giftkidukan', 'status' => BrandStatus::Approved]);
    $this->seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
});

function lampOnSale(string $title, int $pricePaise = 49900, array $personalisation = []): Product
{
    $t = test();
    $product = Product::create(['vertical_id' => $t->lamps->id, 'brand_id' => $t->brand->id, 'title' => $title, 'slug' => Str::slug($title).'-'.uniqid(), 'description' => 'Engraved acrylic on an LED base.', 'qc_status' => ProductQcStatus::Approved, 'personalisation' => $personalisation ?: null]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $t->seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(), 'mrp' => $pricePaise + 50000, 'selling_price' => $pricePaise, 'stock' => 5, 'status' => ListingStatus::Active]);
    $product->forceFill(['buy_box_listing_id' => $listing->id, 'min_price' => $pricePaise, 'in_stock' => true])->save();

    return $product;
}

test('collections are worked out from product titles, as whole words, with at least two products', function () {
    $krishna = lampOnSale('Bal Krishna 3D Night Lamp, Warm White');
    $ganesha = lampOnSale('Ganesha Acrylic LED Lamp');
    lampOnSale('Photo Frame Lamp, Wooden Base'); // "Frame" must not count as "Ram"
    $couple = lampOnSale('Couple Name Lamp for Anniversary', personalisation: ['fields' => [['key' => 'names', 'label' => 'Names', 'type' => 'text']]]);
    lampOnSale('Single Heart Lamp');
    lampOnSale('Doraemon Cartoon Lamp');

    $collections = app(HomeFocus::class)->collections();

    expect($collections['devotional']['ids'])->toEqualCanonicalizing([$krishna->id, $ganesha->id])
        ->and($collections)->toHaveKey('personalised') // the couple lamp asks for names; the photo frame lamp says photo
        ->and($collections['couples']['ids'])->toContain($couple->id)
        ->and($collections)->not->toHaveKey('kids'); // only one cartoon lamp
});

test('the home page shows the lamp intro, collections and rows, not the general sections', function () {
    lampOnSale('Bal Krishna 3D Night Lamp', 16500);
    lampOnSale('Radha Krishna Acrylic Lamp', 25000);
    lampOnSale('Couple Name Lamp', 60000, ['fields' => [['key' => 'names', 'label' => 'Names', 'type' => 'text']]]);
    lampOnSale('Photo Lamp with Your Picture', 70000);

    $this->get(route('home'))->assertOk()
        ->assertSee('data-test="home-lamps-intro"', false)
        ->assertSee('4 designs, from ₹165')
        ->assertSee('Find the right lamp')
        ->assertSee('Devotional lamps')
        ->assertSee(route('products.index', ['collection' => 'devotional'], false), false)
        ->assertSee('New lamp designs')
        ->assertSee('Gifts under ₹299')
        ->assertSee('Personalised lamps')
        ->assertSee('Why people love these lamps')
        ->assertDontSee('Shop by category')
        ->assertDontSee('Meet our sellers');
});

test('a collection opens on the product list with its own heading and chip; an unknown one is ignored', function () {
    lampOnSale('Bal Krishna 3D Night Lamp');
    lampOnSale('Ganesha Acrylic LED Lamp');
    lampOnSale('Star Moon Lamp');

    $this->get(route('products.index', ['collection' => 'devotional']))->assertOk()
        ->assertSeeText('Devotional lamps')
        ->assertSeeText('(2 items)')
        ->assertSee('Collection: Devotional lamps')
        ->assertSee('Bal Krishna 3D Night Lamp')
        ->assertDontSee('Star Moon Lamp');

    $this->get(route('products.index', ['collection' => 'made-up']))->assertOk()
        ->assertSeeText('All Products')
        ->assertSeeText('(3 items)')
        ->assertDontSee('Collection:');
});

test('with the lamp focus switched off, the general home page shows', function () {
    config(['catalog.home_focus' => false]);
    lampOnSale('Bal Krishna 3D Night Lamp');

    $this->get(route('home'))->assertOk()
        ->assertDontSee('data-test="home-lamps-intro"', false)
        ->assertSee('Shop by category');
});

test('a lamp in two collections gives its photo to one tile only; the other tile shows its next lamp', function () {
    $moon = lampOnSale('Plug-in Moon Night Lamp');
    $star = lampOnSale('Colour Changing Star Lamp');
    $both = lampOnSale('Plug-in Colour Changing Night Lamp'); // newest, and in both collections
    foreach ([$moon, $star, $both] as $lamp) {
        ProductImage::create(['product_id' => $lamp->id, 'path' => "product-images/{$lamp->id}.webp", 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    }

    $tiles = collect(Livewire::test('pages::storefront.home-page')->instance()->lampCollections)->keyBy('key');

    expect($tiles['plug-in']['image']->product_id)->toEqual($both->id)
        ->and($tiles['colour-changing']['image']->product_id)->toEqual($star->id);
});

test('a tile repeats a photo only when its collection has no other lamp with one', function () {
    lampOnSale('Colour Changing Star Lamp'); // no photo
    $moon = lampOnSale('Plug-in Moon Night Lamp');
    $both = lampOnSale('Plug-in Colour Changing Night Lamp');
    ProductImage::create(['product_id' => $both->id, 'path' => 'product-images/both.webp', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    ProductImage::create(['product_id' => $moon->id, 'path' => 'product-images/moon.webp', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);

    $tiles = collect(Livewire::test('pages::storefront.home-page')->instance()->lampCollections)->keyBy('key');

    expect($tiles['plug-in']['image']->product_id)->toEqual($both->id)
        ->and($tiles['colour-changing']['image']->product_id)->toEqual($both->id);
});

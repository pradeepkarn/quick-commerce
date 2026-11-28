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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Landing pages for product types (App\Catalog\Support\CategoryLandings): "/table-lamps" is the usual filterable
| list with a keyword-led heading, intro, guide and FAQ while no filter is on.
*/

beforeEach(function () {
    Cache::flush();
    config(['seo.indexing' => true]);
    $category = Category::create(['name' => 'Lights and Lamps', 'slug' => 'lights-and-lamps', 'is_active' => true]);
    $this->lamps = Vertical::create(['category_id' => $category->id, 'name' => 'Table Lamps', 'slug' => 'table-lamps', 'hsn_code' => '9405', 'gst_rate' => 18, 'is_active' => true]);
    $this->stands = Vertical::create(['category_id' => $category->id, 'name' => 'Pen Stands', 'slug' => 'pen-stands', 'hsn_code' => '9403', 'gst_rate' => 18, 'is_active' => true]);
    $this->brand = Brand::create(['name' => 'Giftkidukan', 'slug' => 'giftkidukan', 'status' => BrandStatus::Approved]);
    $this->seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
});

function landingProduct(Vertical $vertical, string $title, int $pricePaise): Product
{
    $t = test();
    $product = Product::create(['vertical_id' => $vertical->id, 'brand_id' => $t->brand->id, 'title' => $title, 'slug' => Str::slug($title).'-'.uniqid(), 'description' => 'Engraved acrylic on an LED base.', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $t->seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(), 'mrp' => $pricePaise + 50000, 'selling_price' => $pricePaise, 'stock' => 5, 'status' => ListingStatus::Active]);
    $product->forceFill(['buy_box_listing_id' => $listing->id, 'min_price' => $pricePaise, 'in_stock' => true])->save();

    return $product;
}

test('the landing address shows the type\'s products with its heading, intro, live starting price, guide and FAQ', function () {
    landingProduct($this->lamps, 'Krishna Acrylic Lamp', 16500);
    landingProduct($this->lamps, 'Photo Lamp with Name', 69900);
    landingProduct($this->stands, 'Wooden Pen Stand', 9900);

    $this->get('/table-lamps')
        ->assertOk()
        ->assertSee('<title>Acrylic LED Table Lamps and 3D Illusion Lamps', false)
        ->assertSee('<link rel="canonical" href="'.url('/table-lamps').'"', false)
        ->assertSee('index, follow', false)
        ->assertSee('Acrylic LED Table Lamps')
        ->assertSee('data-test="landing-intro"', false)
        ->assertSee('Prices start at ₹165.')
        ->assertSee('data-test="landing-guide"', false)
        ->assertSee('What is a 3D illusion lamp?')
        ->assertSee('"@type":"FAQPage"', false)
        ->assertSee('Krishna Acrylic Lamp')
        ->assertSee('Photo Lamp with Name')
        ->assertDontSee('Wooden Pen Stand');
});

test('with a filter, sort or later page it is the plain list: no landing content, and not indexed', function () {
    landingProduct($this->lamps, 'Krishna Acrylic Lamp', 16500);

    foreach (['sort=price_asc', 'min_price=100', 'page=2'] as $query) {
        $this->get('/table-lamps?'.$query)
            ->assertOk()
            ->assertDontSee('data-test="landing-intro"', false)
            ->assertDontSee('data-test="landing-guide"', false)
            ->assertDontSee('FAQPage', false)
            ->assertSee('noindex, follow', false);
    }
});

test('the old filter link moves to the landing address, but only the plain one', function () {
    $this->get('/products?vertical=table-lamps')->assertRedirect(url('/table-lamps'))->assertStatus(301);

    $this->get('/products?vertical=table-lamps&sort=price_asc')->assertOk();
    $this->get('/products?vertical=pen-stands')->assertOk()->assertDontSee('data-test="landing-intro"', false);
});

test('filters keep working on the landing address, and choosing another category moves to the plain list', function () {
    landingProduct($this->lamps, 'Krishna Acrylic Lamp', 16500);
    landingProduct($this->lamps, 'Photo Lamp with Name', 69900);

    Livewire::test('pages::storefront.product-index', ['landing' => 'table-lamps'])
        ->assertSet('vertical', 'table-lamps')
        ->assertSee('Krishna Acrylic Lamp')
        ->set('min_price', '500')
        ->assertDontSee('Krishna Acrylic Lamp')
        ->assertSee('Photo Lamp with Name')
        ->assertNoRedirect()
        ->set('min_price', '')
        ->assertSet('min_price', null)
        ->set('vertical', 'pen-stands')
        ->assertRedirect(route('products.index', ['vertical' => 'pen-stands']));
});

test('links and the sitemap use the landing address', function () {
    expect(CategoryLandings::verticalUrl('table-lamps'))->toBe(url('/table-lamps'))
        ->and(CategoryLandings::verticalUrl('pen-stands'))->toBe(route('products.index', ['vertical' => 'pen-stands']));

    $this->get(route('sitemap.categories'))
        ->assertSee('<loc>'.url('/table-lamps').'</loc>', false)
        ->assertDontSee('vertical=table-lamps', false);
});

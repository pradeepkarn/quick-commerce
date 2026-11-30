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
use Illuminate\Support\Str;

/*
| Product sharing.
*/

beforeEach(function () {
    $this->vertical = Vertical::create(['category_id' => Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid(), 'is_active' => true])->id, 'name' => 'Rattles', 'slug' => 'rattles-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 5, 'is_active' => true]);
    $this->brand = Brand::create(['name' => 'ToyCo', 'slug' => 'toyco-'.uniqid(), 'status' => BrandStatus::Approved]);
    $this->seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
});

function shareProduct(string $title): Product
{
    $t = test();
    $product = Product::create(['vertical_id' => $t->vertical->id, 'brand_id' => $t->brand->id, 'title' => $title, 'slug' => Str::slug($title).'-'.uniqid(), 'description' => 'A nice toy.', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $t->seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(), 'mrp' => 50000, 'selling_price' => 40000, 'stock' => 3, 'status' => ListingStatus::Active]);
    $product->forceFill(['buy_box_listing_id' => $listing->id, 'min_price' => 40000, 'in_stock' => true])->save();

    return $product->fresh();
}

test('the product page has share links with their source', function () {
    $rattle = shareProduct('Wooden Rattle');
    $url = route('product.show', ['slug' => $rattle->slug, 'upid' => $rattle->variants->first()->upid]);

    $this->get($url)->assertOk()
        ->assertSee('data-test="share-button"', false)
        ->assertSee('https://wa.me/?text=', false)
        ->assertSee(rawurlencode($url.'?utm_source=share&utm_medium=whatsapp'), false)
        ->assertSee('data-test="share-copy"', false);
});

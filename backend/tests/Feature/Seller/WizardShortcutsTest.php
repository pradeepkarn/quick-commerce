<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\AttributeType;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Models\VerticalAttribute;
use Database\Seeders\FeeScheduleSeeder;
use Livewire\Livewire;

/**
 * Shortcuts on the add product wizard: declaration from the last product, suggested SKUs, default generic name and
 * net quantity, and the fee preview's GST rate.
 */
function wizardSeller(array $attributes = []): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->withStore()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved, ...$attributes]);

    return $user;
}

function sizedVertical(string $name = 'Stacking Toys', float $gst = 18.0): Vertical
{
    $vertical = Vertical::create([
        'category_id' => Category::create(['name' => 'Toys'])->id,
        'name' => $name,
        'hsn_code' => '9503',
        'gst_rate' => $gst,
    ]);

    VerticalAttribute::create([
        'vertical_id' => $vertical->id,
        'name' => 'Colour',
        'code' => 'colour',
        'type' => AttributeType::Select,
        'is_variant' => true,
        'options' => [
            ['label' => 'Red', 'value' => 'red', 'is_active' => true],
            ['label' => 'Blue', 'value' => 'blue', 'is_active' => true],
        ],
    ]);

    return $vertical;
}

test('a new product starts from the declaration of the seller\'s last submitted product, without the BIS licence', function () {
    $user = wizardSeller();
    $submitted = Product::factory()->approved()->create(['created_by' => $user->sellerProfile->id]);
    SellerProductDeclaration::factory()->create([
        'seller_profile_id' => $user->sellerProfile->id,
        'product_id' => $submitted->id,
        'manufacturer_name' => 'Asha Toys LLP',
        'bis_licence' => 'CM/L-1234567',
    ]);

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->assertSet('declaration.manufacturer_name', 'Asha Toys LLP')
        ->assertSet('declaration.country_of_origin', 'IN')
        ->assertSet('declaration.bis_licence', '')
        ->assertSet('declaration.confirmed', false)
        ->call('startNewProduct')
        ->assertSet('declaration.manufacturer_name', 'Asha Toys LLP');
});

test('with no earlier declaration, consumer care comes from the store support contact', function () {
    $user = wizardSeller(['support_phone' => '9876543210', 'support_email' => 'help@asha.example']);

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->assertSet('declaration.manufacturer_name', '')
        ->assertSet('declaration.consumer_care', 'Phone: 9876543210, Email: help@asha.example');
});

test('a draft with its own declaration keeps it', function () {
    $user = wizardSeller();
    $submitted = Product::factory()->approved()->create(['created_by' => $user->sellerProfile->id]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $user->sellerProfile->id, 'product_id' => $submitted->id, 'manufacturer_name' => 'Older Maker']);
    $draft = Product::factory()->draft()->create(['created_by' => $user->sellerProfile->id]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $user->sellerProfile->id, 'product_id' => $draft->id, 'manufacturer_name' => 'Draft Maker']);

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->assertSet('draftProductId', $draft->id)
        ->assertSet('declaration.manufacturer_name', 'Draft Maker');
});

test('choosing a vertical fills the generic name and a net quantity of 1, without overwriting what the seller typed', function () {
    $user = wizardSeller();
    $vertical = sizedVertical();

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->call('selectVertical', $vertical->id)
        ->assertSet('generic_name', 'Stacking Toys')
        ->assertSet('net_quantity', '1');

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->set('generic_name', 'Ring stacker')
        ->set('net_quantity', '3')
        ->call('selectVertical', $vertical->id)
        ->assertSet('generic_name', 'Ring stacker')
        ->assertSet('net_quantity', '3');
});

test('variant rows get a suggested SKU from brand, title and option, avoiding the seller\'s other SKUs', function () {
    $user = wizardSeller();
    $vertical = sizedVertical();
    $brand = Brand::create(['name' => 'Asha', 'slug' => 'asha', 'status' => BrandStatus::Approved]);

    $other = ProductVariant::factory()->create(['product_id' => Product::factory()->approved()->create()->id]);
    Listing::factory()->create([
        'product_variant_id' => $other->id,
        'seller_profile_id' => $user->sellerProfile->id,
        'sku' => 'ASHA-RAINBOW-RINGS-BLUE',
        'status' => ListingStatus::Active,
    ]);

    $page = Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->set('vertical_id', $vertical->id)
        ->set('brand_id', $brand->id)
        ->set('title', 'Rainbow Rings')
        ->set('currentStep', 4)
        ->call('toggleVariantOption', 'colour', 'red')
        ->call('toggleVariantOption', 'colour', 'blue');

    $skus = collect($page->get('variantRows'))->pluck('sku', 'key')->all();

    expect($skus)->toBe([
        'colour:red' => 'ASHA-RAINBOW-RINGS-RED',
        'colour:blue' => 'ASHA-RAINBOW-RINGS-BLUE-2',
    ]);

    // A SKU the seller typed survives regenerating the grid
    $rows = $page->get('variantRows');
    $rows[0]['sku'] = 'MY-OWN-SKU';
    $page->set('variantRows', $rows)->call('toggleVariantOption', 'colour', 'blue');

    expect(collect($page->get('variantRows'))->pluck('sku')->all())->toBe(['MY-OWN-SKU']);
});

test('the Generic brand is left out of suggested SKUs', function () {
    $user = wizardSeller();
    $vertical = sizedVertical();
    $generic = Brand::create(['name' => 'Generic', 'slug' => 'generic', 'status' => BrandStatus::Approved]);

    $page = Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->set('vertical_id', $vertical->id)
        ->set('brand_id', $generic->id)
        ->set('title', 'Wooden Train')
        ->call('toggleVariantOption', 'colour', 'red');

    expect($page->get('variantRows.0.sku'))->toBe('WOODEN-TRAIN-RED');
});

test('the fee preview uses the vertical\'s GST rate', function () {
    $user = wizardSeller();
    $lowGst = sizedVertical('Board Games', 5.0);
    $highGst = sizedVertical('Electronic Toys', 18.0);
    $this->seed(FeeScheduleSeeder::class);

    $page = Livewire::actingAs($user)->test('pages::seller.products-create')->instance();

    $low = $page->getFeePreview(1000, $lowGst->id);
    $high = $page->getFeePreview(1000, $highGst->id);

    // Taxable value is the price without GST: ₹1000 / 1.05 and ₹1000 / 1.18
    expect($low?->taxableValue->getPaise())->toBe(95238)
        ->and($high?->taxableValue->getPaise())->toBe(84746);
});

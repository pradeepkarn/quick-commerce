<?php

use App\Catalog\Models\PackRead;
use App\Catalog\PhotoRead\PackFields;
use App\Enums\BrandStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerApiToken;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Models\Vertical;
use App\Services\CustomerApiTokenService;
use App\Services\ProductBuyBoxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'catalog.declarations_required_from' => null,
        'photo_read.enabled' => true,
        'photo_read.provider' => 'gemini',
        'photo_read.providers.gemini.key' => 'test-key',
    ]);
    Storage::fake('public');

    $tokens = app(CustomerApiTokenService::class);

    $this->sellerA = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $this->storeA = Store::factory()->create(['merchant_id' => $this->sellerA->id]);
    $this->tokenA = $tokens->issue($this->sellerA->user, 'Seller A', CustomerApiToken::APP_SELLER)['plain'];

    $this->sellerB = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $this->storeB = Store::factory()->create(['merchant_id' => $this->sellerB->id]);
    $this->tokenB = $tokens->issue($this->sellerB->user, 'Seller B', CustomerApiToken::APP_SELLER)['plain'];

    $customer = User::factory()->create();
    $this->customerToken = $tokens->issue($customer, 'Customer', CustomerApiToken::APP_CUSTOMER)['plain'];

    $category = Category::query()->create(['name' => 'Snacks', 'slug' => 'snacks-bc', 'is_active' => true]);
    $this->vertical = Vertical::query()->create([
        'category_id' => $category->id,
        'name' => 'Chips',
        'slug' => 'chips-bc',
        'hsn_code' => '2106',
        'gst_rate' => 12,
        'is_active' => true,
        'requires_fssai' => true,
    ]);
    $this->brand = Brand::query()->create(['name' => 'Lays', 'slug' => 'lays-bc', 'status' => BrandStatus::Approved]);
});

function makeBarcodeProduct(
    $test,
    SellerProfile $creator,
    string $barcode,
    ProductQcStatus $productQc,
    VariantQcStatus $variantQc,
    string $genericName = 'Potato Chips',
    ?string $rejectionReason = null,
): ProductVariant {
    $product = Product::query()->create([
        'vertical_id' => $test->vertical->id,
        'brand_id' => $test->brand->id,
        'title' => 'Classic Salted 50g',
        'generic_name' => $genericName,
        'slug' => 'classic-salted-'.uniqid(),
        'description' => 'Crispy chips',
        'net_quantity' => 50,
        'net_quantity_unit' => NetQuantityUnit::Gram,
        'created_by' => $creator->id,
        'qc_status' => $productQc,
        'qc_notes' => $rejectionReason,
    ]);

    return ProductVariant::query()->create([
        'product_id' => $product->id,
        'upid' => 'UPID'.random_int(100000, 999999),
        'variant_key' => '50g',
        'variant_attributes' => ['pack_size' => '50 g'],
        'barcode' => $barcode,
        'net_quantity' => 50,
        'net_quantity_unit' => NetQuantityUnit::Gram,
        'weight' => 0.1,
        'dimensions' => ['length' => 10, 'width' => 10, 'height' => 5],
        'qc_status' => $variantQc,
    ]);
}

test('barcode lookup returns state none when not in catalogue', function () {
    $this->withToken($this->tokenA)
        ->getJson('/api/v1/seller/products/barcode/8901234567890')
        ->assertOk()
        ->assertJsonPath('data.state', 'none')
        ->assertJsonPath('data.mine', false)
        ->assertJsonPath('data.listing', null)
        ->assertJsonPath('data.catalogProduct', null)
        ->assertJsonPath('data.missingDetails', [])
        ->assertJsonPath('data.rejectionReason', null);
});

test('barcode lookup returns approved state for submitter and another seller', function () {
    $variant = makeBarcodeProduct($this, $this->sellerA, '8901111111111', ProductQcStatus::Approved, VariantQcStatus::Approved);

    $this->withToken($this->tokenA)
        ->getJson('/api/v1/seller/products/barcode/8901111111111')
        ->assertOk()
        ->assertJsonPath('data.state', 'approved')
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.catalogProduct.variantId', (string) $variant->id);

    $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/products/barcode/8901111111111')
        ->assertOk()
        ->assertJsonPath('data.state', 'approved')
        ->assertJsonPath('data.mine', false)
        ->assertJsonPath('data.catalogProduct.variantId', (string) $variant->id);
});

test('pending barcode shows missing details to submitter, minimal info to another seller, and stays hidden from customers until approved', function () {
    $variant = makeBarcodeProduct($this, $this->sellerA, '8902222222222', ProductQcStatus::QcPending, VariantQcStatus::QcPending, genericName: '');

    // Submitter sees pending + missingDetails
    $this->withToken($this->tokenA)
        ->getJson('/api/v1/seller/products/barcode/8902222222222')
        ->assertOk()
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.missingDetails', ['generic name']);

    // Another seller sees minimal pending details (no missingDetails) and can add a listing now
    $resB = $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/products/barcode/8902222222222')
        ->assertOk()
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.mine', false)
        ->assertJsonPath('data.missingDetails', [])
        ->assertJsonPath('data.rejectionReason', null);

    expect(array_keys($resB->json('data.catalogProduct')))->toBe(['productId', 'variantId', 'title', 'variantLabel', 'image']);

    $this->withToken($this->tokenB)
        ->postJson('/api/v1/seller/listings', [
            'variantId' => (string) $variant->id,
            'mrp' => 2500,
            'price' => 2000,
            'stock' => 15,
        ])
        ->assertCreated()
        ->assertJsonPath('data.qcStatus', 'qc_pending');

    // Hidden from customer catalog & cart while pending
    $this->withToken($this->customerToken)->withHeader('X-Store-Id', (string) $this->storeB->id)
        ->getJson("/api/v1/customer/products/{$variant->product_id}")
        ->assertNotFound();

    $this->withToken($this->customerToken)->withHeader('X-Store-Id', (string) $this->storeB->id)
        ->putJson("/api/v1/customer/cart/items/{$variant->id}", ['qty' => 1])
        ->assertStatus(409);

    // Once approved and buy box refreshed, customer sees it and can add to cart
    $variant->product->update(['generic_name' => 'Potato Chips', 'qc_status' => ProductQcStatus::Approved]);
    $variant->update(['qc_status' => VariantQcStatus::Approved]);
    app(ProductBuyBoxService::class)->refresh($variant->product);

    $this->withToken($this->customerToken)->withHeader('X-Store-Id', (string) $this->storeB->id)
        ->getJson("/api/v1/customer/products/{$variant->product_id}")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $variant->product_id);

    $this->withToken($this->customerToken)->withHeader('X-Store-Id', (string) $this->storeB->id)
        ->putJson("/api/v1/customer/cart/items/{$variant->id}", ['qty' => 1])
        ->assertOk()
        ->assertJsonPath('data.itemCount', 1);
});

test('rejected barcode shows reason to submitter and lets another seller submit a new product', function () {
    makeBarcodeProduct($this, $this->sellerA, '8903333333333', ProductQcStatus::Rejected, VariantQcStatus::Rejected, rejectionReason: 'Blurry front photo');

    $this->withToken($this->tokenA)
        ->getJson('/api/v1/seller/products/barcode/8903333333333')
        ->assertOk()
        ->assertJsonPath('data.state', 'rejected')
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.rejectionReason', 'Blurry front photo');

    $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/products/barcode/8903333333333')
        ->assertOk()
        ->assertJsonPath('data.state', 'rejected')
        ->assertJsonPath('data.mine', false)
        ->assertJsonPath('data.catalogProduct', null)
        ->assertJsonPath('data.rejectionReason', null);

    // Another seller can create a new product with the rejected barcode
    $this->withToken($this->tokenB)
        ->postJson('/api/v1/seller/products', [
            'verticalId' => (string) $this->vertical->id,
            'title' => 'Classic Salted 50g New',
            'barcode' => '8903333333333',
            'netQuantity' => 50,
            'netQuantityUnit' => 'g',
            'mrp' => 2000,
            'price' => 2000,
            'stock' => 10,
        ])
        ->assertCreated();

    $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/products/barcode/8903333333333')
        ->assertOk()
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.mine', true);
});

test('read-photos returns 409 without calling AI or logging a read when barcode already exists in catalogue', function () {
    Http::fake();
    makeBarcodeProduct($this, $this->sellerA, '8904444444444', ProductQcStatus::QcPending, VariantQcStatus::QcPending);

    $this->withToken($this->tokenB)
        ->post('/api/v1/seller/products/read-photos', [
            'barcode' => '8904444444444',
            'photos' => [UploadedFile::fake()->image('front.jpg', 400, 400)],
        ], ['Accept' => 'application/json'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'barcode_exists')
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.mine', false);

    Http::assertNothingSent();
    expect(PackRead::query()->count())->toBe(0);
});

test('read-photos proceeds normally when barcode belongs only to another sellers rejected product', function () {
    makeBarcodeProduct($this, $this->sellerA, '8905555555555', ProductQcStatus::Rejected, VariantQcStatus::Rejected, rejectionReason: 'Wrong photo');

    $all = [];
    foreach (array_keys(PackFields::FIELDS) as $name) {
        $all[$name] = ['value' => null, 'sure' => false];
    }
    $all['name'] = ['value' => 'Salted Chips', 'sure' => true];
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['text' => json_encode($all)]]], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
    ])]);

    $this->withToken($this->tokenB)
        ->post('/api/v1/seller/products/read-photos', [
            'barcode' => '8905555555555',
            'photos' => [UploadedFile::fake()->image('front.jpg', 400, 400)],
        ], ['Accept' => 'application/json'])
        ->assertCreated();

    expect(PackRead::query()->count())->toBe(1);
});

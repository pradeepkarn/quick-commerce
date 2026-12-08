<?php

use App\Catalog\Models\PackRead;
use App\Enums\BrandStatus;
use App\Enums\FoodMark;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerApiToken;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\Vertical;
use App\Services\CustomerApiTokenService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    $tokens = app(CustomerApiTokenService::class);

    $this->sellerA = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $this->storeA = Store::factory()->create(['merchant_id' => $this->sellerA->id]);
    $this->tokenA = $tokens->issue($this->sellerA->user, 'Seller A', CustomerApiToken::APP_SELLER)['plain'];

    $this->sellerB = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $this->storeB = Store::factory()->create(['merchant_id' => $this->sellerB->id]);
    $this->tokenB = $tokens->issue($this->sellerB->user, 'Seller B', CustomerApiToken::APP_SELLER)['plain'];

    $category = Category::query()->create(['name' => 'Snacks', 'slug' => 'snacks-edit', 'is_active' => true]);
    $this->vertical = Vertical::query()->create([
        'category_id' => $category->id,
        'name' => 'Biscuits',
        'slug' => 'biscuits-edit',
        'hsn_code' => '1905',
        'gst_rate' => 18,
        'is_active' => true,
        'requires_fssai' => true,
    ]);
    $this->brand = Brand::query()->create(['name' => 'Britannia', 'slug' => 'britannia-edit', 'status' => BrandStatus::Approved]);
});

function makeEditableProduct($test, SellerProfile $creator, ProductQcStatus $status, string $genericName = 'Biscuits', ?string $notes = null): Product
{
    $product = Product::query()->create([
        'vertical_id' => $test->vertical->id,
        'brand_id' => $test->brand->id,
        'title' => 'Good Day Butter',
        'generic_name' => $genericName,
        'slug' => 'good-day-'.uniqid(),
        'description' => 'Butter cookies',
        'food_mark' => FoodMark::Veg,
        'net_quantity' => 100,
        'net_quantity_unit' => NetQuantityUnit::Gram,
        'created_by' => $creator->id,
        'qc_status' => $status,
        'qc_notes' => $notes,
    ]);

    ProductImage::query()->create([
        'product_id' => $product->id,
        'path' => 'products/old.jpg',
        'sort_order' => 1,
        'is_primary' => true,
        'status' => ProductImageStatus::Live,
    ]);

    $variant = ProductVariant::query()->create([
        'product_id' => $product->id,
        'upid' => 'UPID'.random_int(100000, 999999),
        'variant_key' => '100g',
        'variant_attributes' => ['pack_size' => '100 g'],
        'net_quantity' => 100,
        'net_quantity_unit' => NetQuantityUnit::Gram,
        'weight' => 0.1,
        'dimensions' => ['length' => 10, 'width' => 10, 'height' => 5],
        'qc_status' => $status === ProductQcStatus::Approved ? VariantQcStatus::Approved : ($status === ProductQcStatus::Rejected ? VariantQcStatus::Rejected : VariantQcStatus::QcPending),
    ]);

    $storeId = $creator->id === $test->sellerA->id ? $test->storeA->id : $test->storeB->id;
    Listing::query()->create([
        'seller_profile_id' => $creator->id,
        'store_id' => $storeId,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-EDIT-'.$variant->id,
        'mrp' => 3000,
        'selling_price' => 2800,
        'stock' => 10,
        'status' => ListingStatus::Active,
    ]);

    return $product->load(['images', 'variants']);
}

test('only the creator can view or edit shared product details', function () {
    $product = makeEditableProduct($this, $this->sellerA, ProductQcStatus::QcPending);

    $this->withToken($this->tokenA)
        ->getJson("/api/v1/seller/products/{$product->id}")
        ->assertOk()
        ->assertJsonPath('data.title', 'Good Day Butter');

    $this->withToken($this->tokenB)
        ->getJson("/api/v1/seller/products/{$product->id}")
        ->assertForbidden();

    $this->withToken($this->tokenB)
        ->patchJson("/api/v1/seller/products/{$product->id}", ['title' => 'Hijacked'])
        ->assertForbidden();

    expect($product->fresh()->title)->toBe('Good Day Butter');
});

test('fixing and resubmitting a rejected product moves it to qc_pending and admin sees the fixed fields', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Catalog QC', 'admin');
    $role->syncPermissions([AdminPermissions::CATALOG_QC]);
    $admin->assignRole($role);

    $product = makeEditableProduct($this, $this->sellerA, ProductQcStatus::Rejected, genericName: '', notes: 'Missing generic name and blurry photo');
    $oldImageId = $product->images->first()->id;

    $this->withToken($this->tokenA)
        ->patch("/api/v1/seller/products/{$product->id}", [
            'title' => 'Good Day Cashew',
            'genericName' => 'Cookies',
            'netQuantity' => 200,
            'netQuantityUnit' => 'g',
            'foodMark' => 'veg',
            'removeImageIds' => [(string) $oldImageId],
            'newImages' => [UploadedFile::fake()->image('front.jpg', 500, 500)],
            'resubmit' => '1',
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Good Day Cashew')
        ->assertJsonPath('data.genericName', 'Cookies')
        ->assertJsonPath('data.qcStatus', 'qc_pending')
        ->assertJsonPath('data.missingDetails', []);

    $fresh = $product->fresh(['images', 'variants']);
    expect($fresh->qc_status)->toBe(ProductQcStatus::QcPending)
        ->and($fresh->qc_notes)->toBeNull()
        ->and($fresh->variants->first()->qc_status)->toBe(VariantQcStatus::QcPending)
        ->and((float) $fresh->variants->first()->net_quantity)->toBe(200.0)
        ->and(ProductImage::query()->whereKey($oldImageId)->exists())->toBeFalse()
        ->and($fresh->images)->toHaveCount(1);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.catalog.products')
        ->call('openReviewModal', $fresh->id)
        ->assertSee('Good Day Cashew')
        ->assertSee('Cookies')
        ->call('approveProduct', $fresh->id)
        ->assertHasNoErrors();

    expect($fresh->fresh()->qc_status)->toBe(ProductQcStatus::Approved);
});

test('editing an approved product saves pending_changes and pending photos without changing live data', function () {
    $product = makeEditableProduct($this, $this->sellerA, ProductQcStatus::Approved);
    $liveImageId = $product->images->first()->id;

    $this->withToken($this->tokenA)
        ->patch("/api/v1/seller/products/{$product->id}", [
            'title' => 'Good Day Butter New Pack',
            'genericName' => 'Butter Biscuits',
            'removeImageIds' => [(string) $liveImageId],
            'newImages' => [UploadedFile::fake()->image('new.jpg', 500, 500)],
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Good Day Butter New Pack')
        ->assertJsonPath('data.editPending', true);

    $fresh = $product->fresh('images');
    expect($fresh->title)->toBe('Good Day Butter')
        ->and($fresh->generic_name)->toBe('Biscuits')
        ->and($fresh->edit_pending)->toBeTrue()
        ->and($fresh->pending_changes['title'])->toBe('Good Day Butter New Pack')
        ->and($fresh->pending_changes['generic_name'])->toBe('Butter Biscuits')
        ->and($fresh->images->firstWhere('id', $liveImageId)->status)->toBe(ProductImageStatus::PendingRemove)
        ->and($fresh->images->where('status', ProductImageStatus::PendingAdd))->toHaveCount(1);
});

test('seller products list includes canEdit and missingDetails for creator only', function () {
    $product = makeEditableProduct($this, $this->sellerA, ProductQcStatus::QcPending, genericName: '');
    $variant = $product->variants->first();

    Listing::query()->create([
        'seller_profile_id' => $this->sellerB->id,
        'store_id' => $this->storeB->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-B-1',
        'mrp' => 3000,
        'selling_price' => 2800,
        'stock' => 5,
        'status' => ListingStatus::Active,
    ]);

    $this->withToken($this->tokenA)
        ->getJson('/api/v1/seller/products')
        ->assertOk()
        ->assertJsonPath('data.0.canEdit', true)
        ->assertJsonPath('data.0.missingDetails', ['generic name']);

    $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/products')
        ->assertOk()
        ->assertJsonPath('data.0.canEdit', false)
        ->assertJsonPath('data.0.missingDetails', []);
});

test('createProduct accepts up to 5 images, filters kept Snap to add photos, and sets primaryIndex', function () {
    Storage::disk('public')->put('pack-reads/1.jpg', 'img1');
    Storage::disk('public')->put('pack-reads/2.jpg', 'img2');
    $read = PackRead::query()->create([
        'seller_profile_id' => $this->sellerA->id,
        'user_id' => $this->sellerA->user_id,
        'source' => PackRead::SOURCE_SELLER_APP,
        'provider' => 'gemini',
        'model' => 'gemini-3.8-flash',
        'photo_paths' => ['pack-reads/1.jpg', 'pack-reads/2.jpg'],
        'status' => 'read',
        'fields' => [],
    ]);

    $res = $this->withToken($this->tokenA)
        ->post('/api/v1/seller/products', [
            'verticalId' => (string) $this->vertical->id,
            'title' => 'Clean Front Biscuits',
            'netQuantity' => 150,
            'netQuantityUnit' => 'g',
            'mrp' => 3000,
            'price' => 2800,
            'stock' => 12,
            'photoReadId' => (string) $read->id,
            'keepReadPhotoIndexes' => ['1'],
            'primaryIndex' => '2',
            'images' => [
                UploadedFile::fake()->image('front1.jpg', 500, 500),
                UploadedFile::fake()->image('front2.jpg', 500, 500),
            ],
        ], ['Accept' => 'application/json'])
        ->assertCreated();

    $product = Product::query()->with('images')->findOrFail((int) $res->json('data.productId'));
    $images = $product->images->sortBy('sort_order')->values();

    expect($read->fresh()->product_id)->toBe($product->id)
        ->and($images)->toHaveCount(3)
        ->and($images[0]->is_primary)->toBeFalse()
        ->and($images[1]->is_primary)->toBeFalse()
        ->and($images[2]->is_primary)->toBeTrue();
});

test('createProduct enforces maximum 5 uploaded images and updateProduct can change primaryImageId', function () {
    $tooMany = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.jpg", 300, 300), range(1, 6));
    $this->withToken($this->tokenA)
        ->post('/api/v1/seller/products', [
            'verticalId' => (string) $this->vertical->id,
            'title' => 'Too Many Photos',
            'netQuantity' => 100,
            'netQuantityUnit' => 'g',
            'mrp' => 2000,
            'price' => 1800,
            'stock' => 5,
            'images' => $tooMany,
        ], ['Accept' => 'application/json'])
        ->assertStatus(422);

    $product = makeEditableProduct($this, $this->sellerA, ProductQcStatus::QcPending);
    $second = ProductImage::query()->create([
        'product_id' => $product->id,
        'path' => 'products/second.jpg',
        'sort_order' => 2,
        'is_primary' => false,
        'status' => ProductImageStatus::Live,
    ]);

    $this->withToken($this->tokenA)
        ->patchJson("/api/v1/seller/products/{$product->id}", [
            'primaryImageId' => (string) $second->id,
        ])
        ->assertOk();

    expect($second->fresh()->is_primary)->toBeTrue()
        ->and($product->images()->where('is_primary', true)->count())->toBe(1);
});

test('a veg / non-veg change on an approved product waits for QC and goes live on approval', function () {
    $product = makeEditableProduct($this, $this->sellerA, ProductQcStatus::Approved);

    $this->withToken($this->tokenA)
        ->patch("/api/v1/seller/products/{$product->id}", ['foodMark' => 'non_veg'], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.foodMark', 'non_veg')
        ->assertJsonPath('data.editPending', true);

    $fresh = $product->fresh();
    expect($fresh->food_mark)->toBe(FoodMark::Veg)
        ->and($fresh->pending_changes['food_mark'])->toBe('non_veg');

    $fresh->approve(Admin::factory()->create());

    expect($product->fresh()->food_mark)->toBe(FoodMark::NonVeg)
        ->and($product->fresh()->pending_changes)->toBeNull();
});

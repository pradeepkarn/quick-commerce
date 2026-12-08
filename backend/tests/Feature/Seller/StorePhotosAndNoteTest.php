<?php

use App\Enums\BrandStatus;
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
use App\Models\ListingPhoto;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\Vertical;
use App\Services\CustomerApiTokenService;
use App\Services\ProductImageResizer;
use App\Stores\Enums\StoreStaffRole;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['catalog.declarations_required_from' => null]);
    Storage::fake('public');

    $tokens = app(CustomerApiTokenService::class);

    $this->sellerA = SellerProfile::factory()->create(['status' => SellerStatus::Approved, 'store_name' => 'Alpha Store']);
    $this->storeA = Store::factory()->create(['merchant_id' => $this->sellerA->id, 'name' => 'Alpha Store']);
    $this->tokenA = $tokens->issue($this->sellerA->user, 'Seller A', CustomerApiToken::APP_SELLER)['plain'];

    $this->sellerB = SellerProfile::factory()->create(['status' => SellerStatus::Approved, 'store_name' => 'Beta Store']);
    $this->storeB = Store::factory()->create(['merchant_id' => $this->sellerB->id, 'name' => 'Beta Store']);
    $this->tokenB = $tokens->issue($this->sellerB->user, 'Seller B', CustomerApiToken::APP_SELLER)['plain'];

    $pickerUser = staffMember($this->storeA, StoreStaffRole::Picker);
    $this->pickerToken = staffToken($pickerUser);

    $category = Category::query()->create(['name' => 'Dairy', 'slug' => 'dairy-t4', 'is_active' => true]);
    $vertical = Vertical::query()->create([
        'category_id' => $category->id,
        'name' => 'Milk',
        'slug' => 'milk-t4',
        'hsn_code' => '0401',
        'gst_rate' => 0,
        'is_active' => true,
        'requires_fssai' => true,
    ]);
    $brand = Brand::query()->create(['name' => 'Amul', 'slug' => 'amul-t4', 'status' => BrandStatus::Approved]);

    $this->product = Product::query()->create([
        'vertical_id' => $vertical->id,
        'brand_id' => $brand->id,
        'title' => 'Amul Taaza 500ml',
        'generic_name' => 'Toned Milk',
        'slug' => 'amul-taaza-t4',
        'description' => 'Fresh milk',
        'net_quantity' => 500,
        'net_quantity_unit' => NetQuantityUnit::Millilitre,
        'qc_status' => ProductQcStatus::Approved,
    ]);

    ProductImage::query()->create([
        'product_id' => $this->product->id,
        'path' => 'products/catalogue-milk.jpg',
        'sort_order' => 1,
        'is_primary' => true,
        'status' => ProductImageStatus::Live,
    ]);

    $variant = ProductVariant::query()->create([
        'product_id' => $this->product->id,
        'upid' => 'UPID'.random_int(100000, 999999),
        'variant_key' => '500ml',
        'variant_attributes' => ['pack_size' => '500 ml'],
        'net_quantity' => 500,
        'net_quantity_unit' => NetQuantityUnit::Millilitre,
        'weight' => 0.5,
        'dimensions' => ['length' => 10, 'width' => 10, 'height' => 10],
        'qc_status' => VariantQcStatus::Approved,
    ]);

    $this->listingA = Listing::query()->create([
        'seller_profile_id' => $this->sellerA->id,
        'store_id' => $this->storeA->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-T4-A',
        'mrp' => 3000,
        'selling_price' => 2800,
        'stock' => 10,
        'status' => ListingStatus::Active,
    ]);
});

test('seller can upload up to 3 store photos and a 4th is refused', function () {
    $this->withToken($this->tokenA)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [
                UploadedFile::fake()->image('p1.jpg', 400, 400),
                UploadedFile::fake()->image('p2.jpg', 400, 400),
            ],
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(2, 'data.photos');

    $this->withToken($this->tokenA)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [UploadedFile::fake()->image('p3.jpg', 400, 400)],
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(3, 'data.photos');

    $this->withToken($this->tokenA)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [UploadedFile::fake()->image('p4.jpg', 400, 400)],
        ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.fields.photos.0', 'You can add up to 3 store photos per listing.');
});

test('another seller cannot add to or delete from your listing photos', function () {
    $photo = ListingPhoto::query()->create([
        'listing_id' => $this->listingA->id,
        'path' => 'listing-photos/test.jpg',
        'sort_order' => 1,
    ]);

    $this->withToken($this->tokenB)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [UploadedFile::fake()->image('p1.jpg', 300, 300)],
        ], ['Accept' => 'application/json'])
        ->assertNotFound();

    $this->withToken($this->tokenB)
        ->deleteJson("/api/v1/seller/listings/{$this->listingA->id}/photos/{$photo->id}")
        ->assertNotFound();

    expect(ListingPhoto::query()->whereKey($photo->id)->exists())->toBeTrue();
});

test('seller without manage_catalog cannot upload or delete listing photos', function () {
    $photo = ListingPhoto::query()->create([
        'listing_id' => $this->listingA->id,
        'path' => 'listing-photos/test2.jpg',
        'sort_order' => 1,
    ]);

    $this->withToken($this->pickerToken)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [UploadedFile::fake()->image('p1.jpg', 300, 300)],
        ], ['Accept' => 'application/json'])
        ->assertForbidden();

    $this->withToken($this->pickerToken)
        ->deleteJson("/api/v1/seller/listings/{$this->listingA->id}/photos/{$photo->id}")
        ->assertForbidden();
});

test('listing note is trimmed, cleared when empty, and rejected over 80 characters', function () {
    $this->withToken($this->tokenA)
        ->patchJson("/api/v1/seller/listings/{$this->listingA->id}", [
            'note' => '  Chilled & fresh  ',
        ])
        ->assertOk()
        ->assertJsonPath('data.note', 'Chilled & fresh');

    $this->withToken($this->tokenA)
        ->patchJson("/api/v1/seller/listings/{$this->listingA->id}", [
            'note' => '   ',
        ])
        ->assertOk()
        ->assertJsonPath('data.note', null);

    $this->withToken($this->tokenA)
        ->patchJson("/api/v1/seller/listings/{$this->listingA->id}", [
            'note' => str_repeat('a', 81),
        ])
        ->assertStatus(422);
});

test('customer product API shows store photos first then catalogue photos plus storeNote, and admin removal hides the photo', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Catalog QC', 'admin');
    $role->syncPermissions([AdminPermissions::CATALOG_QC]);
    $admin->assignRole($role);

    $this->withToken($this->tokenA)
        ->patchJson("/api/v1/seller/listings/{$this->listingA->id}", ['note' => 'Chilled'])
        ->assertOk();

    $res = $this->withToken($this->tokenA)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [UploadedFile::fake()->image('store-front.jpg', 400, 400)],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    $photoId = (int) $res->json('data.photos.0.id');

    $this->flushHeaders();
    $customerRes = $this->withHeaders(['X-Store-Id' => $this->storeA->id, 'X-Device-Id' => 'dev-1'])
        ->getJson("/api/v1/customer/products/{$this->product->id}")
        ->assertOk()
        ->assertJsonPath('data.storeNote', 'Chilled')
        ->assertJsonCount(2, 'data.images');

    expect($customerRes->json('data.images.0.url'))->toContain('listing-photos')
        ->and($customerRes->json('data.images.1.url'))->toContain('catalogue-milk');

    $this->flushHeaders();
    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.catalog.store-photos')
        ->assertSee('Amul Taaza 500ml')
        ->assertSee('Alpha Store')
        ->call('removePhoto', $photoId)
        ->assertHasNoErrors();

    $after = $this->withHeaders(['X-Store-Id' => $this->storeA->id, 'X-Device-Id' => 'dev-1'])
        ->getJson("/api/v1/customer/products/{$this->product->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data.images');

    expect($after->json('data.images.0.url'))->toContain('catalogue-milk');
});

test('store photos get small WebP copies for thumbnails, and deleting a photo removes them', function () {
    $this->withToken($this->tokenA)
        ->post("/api/v1/seller/listings/{$this->listingA->id}/photos", [
            'photos' => [UploadedFile::fake()->image('big.jpg', 800, 600)],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    $photo = ListingPhoto::query()->where('listing_id', $this->listingA->id)->firstOrFail();
    $small = ProductImageResizer::resizedPath($photo->path, 320);

    expect($photo->resized_widths)->toBe([320, 640, 800])
        ->and(Storage::disk('public')->exists($small))->toBeTrue()
        ->and($photo->url(320))->toEndWith('-320.webp');

    $this->withToken($this->tokenA)
        ->delete("/api/v1/seller/listings/{$this->listingA->id}/photos/{$photo->id}", [], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(0, 'data.photos');

    expect(Storage::disk('public')->exists($small))->toBeFalse()
        ->and(Storage::disk('public')->exists($photo->path))->toBeFalse();
});

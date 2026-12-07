<?php

use App\Catalog\PhotoRead\PackFields;
use App\Enums\BrandStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerApiToken;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\Vertical;
use App\Services\CustomerApiTokenService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    Store::factory()->create(['merchant_id' => $this->seller->id]);
    $this->token = app(CustomerApiTokenService::class)->issue(
        $this->seller->user,
        'Seller phone',
        CustomerApiToken::APP_SELLER,
    )['plain'];

    $category = Category::query()->create(['name' => 'Snacks', 'slug' => 'snacks-gen', 'is_active' => true]);
    $this->vertical = Vertical::query()->create([
        'category_id' => $category->id,
        'name' => 'Biscuits & Cookies',
        'slug' => 'biscuits-cookies-gen',
        'hsn_code' => '1905',
        'gst_rate' => 18,
        'is_active' => true,
        'requires_fssai' => true,
    ]);
});

test('createProduct defaults generic_name to the vertical name when omitted', function () {
    $res = $this->withToken($this->token)->postJson('/api/v1/seller/products', [
        'verticalId' => (string) $this->vertical->id,
        'title' => 'Parle-G Gold',
        'netQuantity' => 250,
        'netQuantityUnit' => 'g',
        'mrp' => 3500,
        'price' => 3000,
        'stock' => 20,
    ])->assertCreated();

    $product = Product::query()->findOrFail((int) $res->json('data.productId'));
    expect($product->generic_name)->toBe('Biscuits & Cookies')
        ->and($product->missingDeclarations())->toBe([]);
});

test('createProduct saves explicit genericName when provided', function () {
    $res = $this->withToken($this->token)->postJson('/api/v1/seller/products', [
        'verticalId' => (string) $this->vertical->id,
        'title' => 'Parle-G Gold',
        'genericName' => 'Biscuits',
        'netQuantity' => 250,
        'netQuantityUnit' => 'g',
        'mrp' => 3500,
        'price' => 3000,
        'stock' => 20,
    ])->assertCreated();

    $product = Product::query()->findOrFail((int) $res->json('data.productId'));
    expect($product->generic_name)->toBe('Biscuits')
        ->and($product->missingDeclarations())->toBe([]);
});

test('PackFields cleans genericName', function () {
    $long = str_repeat('a', 150);
    $cleaned = PackFields::clean([
        'genericName' => ['value' => "  {$long}  ", 'sure' => true],
    ], [(string) $this->vertical->id]);

    expect($cleaned['genericName']['value'])->toBe(str_repeat('a', 120))
        ->and($cleaned['genericName']['sure'])->toBeTrue();

    $blank = PackFields::clean([
        'genericName' => ['value' => '   ', 'sure' => true],
    ], [(string) $this->vertical->id]);

    expect($blank['genericName'])->toBe(['value' => null, 'sure' => false]);
});

test('admin approval is not blocked for an app-created product', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Catalog QC', 'admin');
    $role->syncPermissions([AdminPermissions::CATALOG_QC]);
    $admin->assignRole($role);

    $res = $this->withToken($this->token)->postJson('/api/v1/seller/products', [
        'verticalId' => (string) $this->vertical->id,
        'title' => 'Marie Gold',
        'brandName' => 'Britannia',
        'netQuantity' => 200,
        'netQuantityUnit' => 'g',
        'mrp' => 3000,
        'price' => 2800,
        'stock' => 15,
    ])->assertCreated();

    $listing = Listing::query()->findOrFail((int) $res->json('data.listingId'));
    $product = $listing->variant->product;
    $product->brand()->update(['status' => BrandStatus::Approved]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.catalog.products')
        ->call('openReviewModal', $product->id)
        ->call('approveProduct', $product->id)
        ->assertHasNoErrors();

    expect($product->fresh()->qc_status)->toBe(ProductQcStatus::Approved);
});

test('backfill migration fills generic_name on app-created pending products with empty generic_name', function () {
    $brand = Brand::query()->create(['name' => 'Local', 'slug' => 'local-gen', 'status' => BrandStatus::Approved]);

    $missingAppProduct = Product::query()->create([
        'vertical_id' => $this->vertical->id,
        'brand_id' => $brand->id,
        'title' => 'Old App Product',
        'generic_name' => '',
        'slug' => 'old-app-product',
        'description' => 'Desc',
        'net_quantity' => 100,
        'net_quantity_unit' => 'g',
        'created_by' => $this->seller->id,
        'qc_status' => ProductQcStatus::QcPending,
    ]);

    $alreadySet = Product::query()->create([
        'vertical_id' => $this->vertical->id,
        'brand_id' => $brand->id,
        'title' => 'Already Has Generic',
        'generic_name' => 'Cookies',
        'slug' => 'already-has-generic',
        'description' => 'Desc',
        'net_quantity' => 100,
        'net_quantity_unit' => 'g',
        'created_by' => $this->seller->id,
        'qc_status' => ProductQcStatus::QcPending,
    ]);

    $migration = require database_path('migrations/2026_12_07_000001_backfill_generic_name_on_app_products.php');
    $migration->up();

    expect($missingAppProduct->fresh()->generic_name)->toBe('Biscuits & Cookies')
        ->and($alreadySet->fresh()->generic_name)->toBe('Cookies');
});

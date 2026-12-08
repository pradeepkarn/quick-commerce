<?php

use App\Catalog\Models\CatalogueReport;
use App\Enums\BrandStatus;
use App\Enums\CatalogueReportStatus;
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
use App\Stores\Enums\StoreStaffRole;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    $category = Category::query()->create(['name' => 'Dairy', 'slug' => 'dairy-t5', 'is_active' => true]);
    $vertical = Vertical::query()->create([
        'category_id' => $category->id,
        'name' => 'Milk',
        'slug' => 'milk-t5',
        'hsn_code' => '0401',
        'gst_rate' => 0,
        'is_active' => true,
        'requires_fssai' => true,
    ]);
    $brand = Brand::query()->create(['name' => 'Amul', 'slug' => 'amul-t5', 'status' => BrandStatus::Approved]);

    $this->product = Product::query()->create([
        'vertical_id' => $vertical->id,
        'brand_id' => $brand->id,
        'title' => 'Amul Taaza 500ml',
        'generic_name' => 'Toned Milk',
        'slug' => 'amul-taaza-t5',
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

    $this->variant = $variant = ProductVariant::query()->create([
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
        'sku' => 'SKU-T5-A',
        'mrp' => 3000,
        'selling_price' => 2800,
        'stock' => 10,
        'status' => ListingStatus::Active,
    ]);
});

function catalogueQcAdmin(): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Catalog QC', 'admin');
    $role->syncPermissions([AdminPermissions::CATALOG_QC]);
    $admin->assignRole($role);

    return $admin;
}

test('a seller reports a wrong catalogue detail and sees it in My reports', function () {
    $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", [
            'field' => 'size',
            'message' => '  The pack says 450 ml, not 500 ml  ',
            'variantId' => (string) $this->variant->id,
        ])
        ->assertCreated()
        ->assertJsonPath('data.productTitle', 'Amul Taaza 500ml')
        ->assertJsonPath('data.field', 'size')
        ->assertJsonPath('data.message', 'The pack says 450 ml, not 500 ml')
        ->assertJsonPath('data.variantLabel', '500 ml')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.adminNote', null);

    $report = CatalogueReport::query()->sole();
    expect($report->seller_profile_id)->toBe($this->sellerB->id)
        ->and($report->user_id)->toBe($this->sellerB->user_id)
        ->and($report->product_variant_id)->toBe($this->variant->id);

    $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/catalogue/reports')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $report->id)
        ->assertJsonPath('nextCursor', null);
});

test('the same open report twice is refused, but another field or a resolved one is fine', function () {
    $send = fn (string $field) => $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => $field, 'message' => 'Photo shows the 1 litre pack']);

    $send('photo')->assertCreated();
    $send('photo')->assertStatus(422)->assertJsonPath('error.fields.field.0', 'You already reported this. We will look at it soon.');
    $send('name')->assertCreated();

    CatalogueReport::query()->where('field', 'photo')->firstOrFail()->resolve(catalogueQcAdmin(), CatalogueReportStatus::NotChanged, null);
    $send('photo')->assertCreated();

    // Another store reporting the same thing is its own report
    $this->withToken($this->tokenA)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'photo', 'message' => 'Wrong photo'])
        ->assertCreated();
});

test('reports are checked: unknown product, bad field, short message, variant of another product', function () {
    $this->withToken($this->tokenB)
        ->postJson('/api/v1/seller/catalogue/999999/reports', ['field' => 'name', 'message' => 'Wrong name'])
        ->assertNotFound();

    $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'price', 'message' => 'Too costly'])
        ->assertStatus(422);

    $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'name', 'message' => 'no'])
        ->assertStatus(422);

    $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'name', 'message' => 'Wrong name', 'variantId' => '999999'])
        ->assertCreated()
        ->assertJsonPath('data.variantLabel', null);

    $this->product->update(['qc_status' => ProductQcStatus::Rejected]);
    $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'size', 'message' => 'Wrong size'])
        ->assertNotFound();
});

test('a seller sees only their own reports', function () {
    $this->withToken($this->tokenA)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'barcode', 'message' => 'Barcode is 8901262150019'])
        ->assertCreated();

    $this->withToken($this->tokenB)->getJson('/api/v1/seller/catalogue/reports')->assertOk()->assertJsonCount(0, 'data');
    $this->withToken($this->tokenA)->getJson('/api/v1/seller/catalogue/reports')->assertOk()->assertJsonCount(1, 'data');
});

test('staff without manage_catalog cannot report or list reports', function () {
    $this->withToken($this->pickerToken)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'name', 'message' => 'Wrong name'])
        ->assertForbidden();
    $this->withToken($this->pickerToken)->getJson('/api/v1/seller/catalogue/reports')->assertForbidden();
});

test('admin resolves a report and the store sees the outcome and note', function () {
    $this->withToken($this->tokenB)
        ->postJson("/api/v1/seller/catalogue/{$this->product->id}/reports", ['field' => 'veg_mark', 'message' => 'It has the green mark'])
        ->assertCreated();
    $report = CatalogueReport::query()->sole();
    $admin = catalogueQcAdmin();

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.catalog.catalogue-reports')
        ->assertSee('Amul Taaza 500ml')
        ->assertSee('Beta Store')
        ->assertSee('It has the green mark')
        ->set("notes.{$report->id}", 'Veg mark corrected, thanks')
        ->call('resolve', $report->id, 'fixed')
        ->assertHasNoErrors()
        ->assertDontSee('It has the green mark')
        ->set('status', 'fixed')
        ->assertSee('Veg mark corrected, thanks');

    $this->withToken($this->tokenB)
        ->getJson('/api/v1/seller/catalogue/reports')
        ->assertOk()
        ->assertJsonPath('data.0.status', 'fixed')
        ->assertJsonPath('data.0.adminNote', 'Veg mark corrected, thanks');

    expect($report->fresh()->resolved_by_admin_id)->toBe($admin->id);
});

test('only catalogue QC admins can open the reports page', function () {
    $this->get(route('admin.catalog.reports'))->assertRedirect();

    $plain = Admin::factory()->create();
    $this->actingAs($plain, 'admin')->get(route('admin.catalog.reports'))->assertForbidden();

    $this->actingAs(catalogueQcAdmin(), 'admin')->get(route('admin.catalog.reports'))->assertOk()->assertSee('Catalogue reports');
});

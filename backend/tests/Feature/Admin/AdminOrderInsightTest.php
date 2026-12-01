<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Artisan::call('permissions:sync');
});

function createAdminWithPermissions(array $permissions): Admin
{
    $admin = Admin::factory()->create();
    $role = Role::create([
        'name' => 'Role_'.uniqid(),
        'guard_name' => 'admin',
    ]);
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

function setupAdminOrderInsightContext(): array
{
    $customer = User::factory()->create([
        'name' => 'John Customer Doe',
        'email' => 'john.doe@example.com',
        'phone' => '9876543210',
    ]);

    $address = CustomerAddress::create([
        'user_id' => $customer->id,
        'name' => 'John Doe Delivery',
        'phone' => '9876543210',
        'address_line' => '123 Toy Lane',
        'locality' => 'Indiranagar',
        'city' => 'Bengaluru',
        'state' => 'Karnataka',
        'pincode' => '560038',
        'type' => 'home',
        'is_default' => true,
    ]);

    $brand = Brand::create(['name' => 'InsightBrand', 'slug' => 'insightbrand-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'InsightToys', 'slug' => 'insighttoys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Robotics', 'slug' => 'robotics-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 18.0]);

    // Seller A
    $sellerUserA = User::factory()->create(['name' => 'Seller Alice Owner', 'email' => 'alice@seller.com']);
    $sellerA = SellerProfile::factory()->create([
        'user_id' => $sellerUserA->id,
        'status' => SellerStatus::Approved,
        'store_name' => 'Alpha Galaxy Store',
        'gstin' => '27AAAAA1111A1Z1',
        'pickup_state' => 'Maharashtra',
    ]);

    // Seller B
    $sellerUserB = User::factory()->create(['name' => 'Seller Bob Owner', 'email' => 'bob@seller.com']);
    $sellerB = SellerProfile::factory()->create([
        'user_id' => $sellerUserB->id,
        'status' => SellerStatus::Approved,
        'store_name' => 'Beta Nebula Shop',
        'gstin' => '29BBBBB2222B1Z2',
        'pickup_state' => 'Karnataka',
    ]);

    // Products & Variants
    $prod1 = Product::create([
        'vertical_id' => $vert->id,
        'brand_id' => $brand->id,
        'title' => 'Alpha Super Mech',
        'slug' => 'alpha-super-mech-'.uniqid(),
        'description' => 'A large mech robot',
        'qc_status' => ProductQcStatus::Approved,
    ]);
    ProductImage::create(['product_id' => $prod1->id, 'path' => 'products/p1.jpg', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    $var1 = ProductVariant::create([
        'product_id' => $prod1->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => ['color' => 'Red'],
        'attribute_snapshot' => ['color' => ['value' => 'Red', 'label' => 'Red Color']],
        'qc_status' => VariantQcStatus::Approved,
    ]);
    $listingA = Listing::create([
        'seller_profile_id' => $sellerA->id,
        'product_variant_id' => $var1->id,
        'sku' => 'SKU-ALPHAMECH-RED',
        'mrp' => 150000,
        'selling_price' => 100000,
        'stock' => 20,
        'status' => ListingStatus::Active,
    ]);

    $prod2 = Product::create([
        'vertical_id' => $vert->id,
        'brand_id' => $brand->id,
        'title' => 'Beta Stellar Drone',
        'slug' => 'beta-stellar-drone-'.uniqid(),
        'description' => 'A flying drone',
        'qc_status' => ProductQcStatus::Approved,
    ]);
    ProductImage::create(['product_id' => $prod2->id, 'path' => 'products/p2.jpg', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    $var2 = ProductVariant::create([
        'product_id' => $prod2->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => ['color' => 'Blue'],
        'attribute_snapshot' => ['color' => ['value' => 'Blue', 'label' => 'Blue Color']],
        'qc_status' => VariantQcStatus::Approved,
    ]);
    $listingB = Listing::create([
        'seller_profile_id' => $sellerB->id,
        'product_variant_id' => $var2->id,
        'sku' => 'SKU-BETADRONE-BLU',
        'mrp' => 80000,
        'selling_price' => 50000,
        'stock' => 20,
        'status' => ListingStatus::Active,
    ]);

    return compact(
        'customer',
        'address',
        'sellerA',
        'sellerB',
        'sellerUserA',
        'sellerUserB',
        'listingA',
        'listingB',
        'var1',
        'var2',
        'prod1',
        'prod2'
    );
}

test('admin seller show orders tab is permission-gated and displays correct seller summary and top products', function () {
    $ctx = setupAdminOrderInsightContext();

    $service = app(OrderService::class);
    $order1 = $service->place(new PlaceOrderData(
        userId: $ctx['customer']->id,
        addressId: $ctx['address']->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listingA']->id, 'qty' => 2],
        ],
        expectedTotal: 200000,
        idempotencyKey: (string) Str::ulid()
    ));

    $order2 = $service->place(new PlaceOrderData(
        userId: $ctx['customer']->id,
        addressId: $ctx['address']->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listingA']->id, 'qty' => 1],
            ['listing_id' => $ctx['listingB']->id, 'qty' => 1],
        ],
        expectedTotal: 150000,
        idempotencyKey: (string) Str::ulid()
    ));

    // Cancel Seller A's package on order 2
    $soA2 = $order2->sellerOrders()->where('seller_profile_id', $ctx['sellerA']->id)->firstOrFail();
    $service->cancelSellerOrder($soA2, 'admin', 1, 'Stock damaged');

    // 1. Admin with sellers.view but WITHOUT orders.view
    $sellerAdminOnly = createAdminWithPermissions([
        AdminPermissions::SELLERS_VIEW,
    ]);

    // Overview tab works
    Livewire::actingAs($sellerAdminOnly, 'admin')
        ->test('pages::admin.sellers-show', ['sellerProfile' => $ctx['sellerA']])
        ->assertOk()
        ->assertDontSeeHtml('data-test="tab-orders"');

    // Setting tab=orders directly aborts with 403
    Livewire::actingAs($sellerAdminOnly, 'admin')
        ->withQueryParams(['tab' => 'orders'])
        ->test('pages::admin.sellers-show', ['sellerProfile' => $ctx['sellerA']])
        ->assertForbidden();

    // 2. Admin with both sellers.view and orders.view
    $authorizedAdmin = createAdminWithPermissions([
        AdminPermissions::SELLERS_VIEW,
        AdminPermissions::ORDERS_VIEW,
    ]);

    $test = Livewire::actingAs($authorizedAdmin, 'admin')
        ->withQueryParams(['tab' => 'orders'])
        ->test('pages::admin.sellers-show', ['sellerProfile' => $ctx['sellerA']])
        ->assertOk()
        ->assertSeeHtml('data-test="seller-orders-tab-content"');

    // Seller A has 2 orders: order1 (₹2000) active, order2 (₹1000) cancelled
    // Total orders = 2, Gross = 300000 (₹3000), Cancelled = 100000 (₹1000), Net = 200000 (₹2000), Items sold = 2
    $test->assertSeeHtml('data-test="seller-summary-orders-count"')
        ->assertSee('2')
        ->assertSeeHtml('data-test="seller-summary-net-value"')
        ->assertSee('2,000')
        ->assertSeeHtml('data-test="seller-summary-gross-value"')
        ->assertSee('3,000')
        ->assertSeeHtml('data-test="seller-summary-cancelled-value"')
        ->assertSee('1,000')
        ->assertSeeHtml('data-test="seller-summary-items-sold"')
        ->assertSee('2');

    // Top 5 products by UPID
    $test->assertSeeHtml('data-test="top-product-title"')
        ->assertSee('Alpha Super Mech')
        ->assertSeeHtml('data-test="top-product-units"')
        ->assertSee('2');
});

test('admin customer details orders tab is permission-gated and displays customer spending analytics including partial cancellation AOV', function () {
    $ctx = setupAdminOrderInsightContext();

    $service = app(OrderService::class);

    // Order 1: 2 packages -> Seller A (₹1000) and Seller B (₹500, cancelled)
    // Gross = 1500, Net = 1000. It has 1 active package, so counts towards AOV!
    $order1 = $service->place(new PlaceOrderData(
        userId: $ctx['customer']->id,
        addressId: $ctx['address']->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listingA']->id, 'qty' => 1],
            ['listing_id' => $ctx['listingB']->id, 'qty' => 1],
        ],
        expectedTotal: 150000,
        idempotencyKey: (string) Str::ulid()
    ));

    $soB1 = $order1->sellerOrders()->where('seller_profile_id', $ctx['sellerB']->id)->firstOrFail();
    $service->cancelSellerOrder($soB1, 'admin', 1, 'Customer changed mind');

    // Order 2: 1 package -> Seller A (₹2000) fully active
    $order2 = $service->place(new PlaceOrderData(
        userId: $ctx['customer']->id,
        addressId: $ctx['address']->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listingA']->id, 'qty' => 2],
        ],
        expectedTotal: 200000,
        idempotencyKey: (string) Str::ulid()
    ));

    // Total orders = 2
    // Gross value = 150000 + 200000 = 350000 (₹3500)
    // Cancelled value = 50000 (₹500)
    // Net value (total spent) = 300000 (₹3000)
    // Orders with >= 1 non-cancelled package = 2 (Order 1 has Seller A, Order 2 has Seller A)
    // AOV = 300000 / 2 = 150000 (₹1500)

    // 1. Admin with customers.view but WITHOUT orders.view
    $customerAdminOnly = createAdminWithPermissions([
        AdminPermissions::CUSTOMERS_VIEW,
    ]);

    Livewire::actingAs($customerAdminOnly, 'admin')
        ->test('pages::admin.customer-details', ['user' => $ctx['customer']])
        ->assertOk()
        ->assertDontSeeHtml('data-test="tab-orders"');

    // Accessing tab=orders directly aborts with 403
    Livewire::actingAs($customerAdminOnly, 'admin')
        ->withQueryParams(['tab' => 'orders'])
        ->test('pages::admin.customer-details', ['user' => $ctx['customer']])
        ->assertForbidden();

    // 2. Admin with both customers.view and orders.view
    $authorizedAdmin = createAdminWithPermissions([
        AdminPermissions::CUSTOMERS_VIEW,
        AdminPermissions::ORDERS_VIEW,
    ]);

    $test = Livewire::actingAs($authorizedAdmin, 'admin')
        ->withQueryParams(['tab' => 'orders'])
        ->test('pages::admin.customer-details', ['user' => $ctx['customer']])
        ->assertOk()
        ->assertSeeHtml('data-test="customer-orders-tab-content"');

    $test->assertSeeHtml('data-test="customer-summary-orders-count"')
        ->assertSee('2')
        ->assertSeeHtml('data-test="customer-summary-total-spent"')
        ->assertSee('3,000')
        ->assertSeeHtml('data-test="customer-summary-gross-value"')
        ->assertSee('3,500')
        ->assertSeeHtml('data-test="customer-summary-cancelled-value"')
        ->assertSee('500')
        ->assertSeeHtml('data-test="customer-summary-aov"')
        ->assertSee('1,500');

    // Both orders appear in paginated table
    $test->assertSee($order1->order_number)
        ->assertSee($order2->order_number);
});

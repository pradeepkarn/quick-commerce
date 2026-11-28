<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\AdminActivityLog;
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
use App\Orders\Contracts\SellerOrderShippingDetailsLookupInterface;
use App\Orders\Data\SellerPickupSnapshot;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Orders\Services\SellerOrderFulfillmentService;
use App\Orders\Services\SellerOrderPickupService;
use App\Sellers\DTOs\SellerPickupAddressDto;
use App\Services\UpidGenerator;
use App\Shipping\Models\SellerShippingProfile;
use App\Shipping\Services\SellerWarehouseRegistry;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/**
 * One approved seller with one listing, and a customer with an address: enough to place a real order.
 *
 * @return array{seller: SellerProfile, listing: Listing, customer: User, address: CustomerAddress}
 */
function snapshotShop(): array
{
    $brand = Brand::create(['name' => 'ToyBrand', 'slug' => 'toybrand-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Blocks', 'slug' => 'blocks-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 12.0]);

    $sellerUser = User::factory()->create(['email' => 'asha@example.com']);
    $seller = SellerProfile::factory()->create([
        'user_id' => $sellerUser->id,
        'status' => SellerStatus::Approved,
        'store_name' => 'Asha Toys',
        'legal_name' => 'Asha Toys LLP',
        'business_type' => 'llp',
        'gstin' => '27ABCDE1234F1Z5',
        'pan' => 'ABCDE1234F',
        'support_phone' => '9876543210',
        'pickup_address_line1' => '12 Market Road',
        'pickup_address_line2' => 'Near Bus Stand',
        'pickup_city' => 'Pune',
        'pickup_state' => 'Maharashtra',
        'pickup_postal_code' => '411001',
    ]);

    $product = Product::create([
        'vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Building Blocks Set',
        'slug' => 'blocks-set-'.uniqid(), 'description' => 'Colourful blocks', 'qc_status' => ProductQcStatus::Approved,
    ]);
    ProductImage::create(['product_id' => $product->id, 'path' => 'products/p1.jpg', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    $variant = ProductVariant::create([
        'product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => ['pieces' => '100'],
        'attribute_snapshot' => ['pieces' => ['value' => '100', 'label' => '100 Pcs']], 'qc_status' => VariantQcStatus::Approved,
    ]);
    $listing = Listing::create([
        'seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.uniqid(),
        'mrp' => 100000, 'selling_price' => 80000, 'stock' => 5, 'status' => ListingStatus::Active,
    ]);

    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Priya Patel', 'phone' => '9876501234', 'pincode' => '400001',
        'locality' => 'Fort', 'address_line' => '50 Flora Fountain', 'city' => 'Mumbai', 'state' => 'Maharashtra',
        'type' => 'home', 'is_default' => true,
    ]);

    return compact('seller', 'listing', 'customer', 'address');
}

/**
 * @param  array{seller: SellerProfile, listing: Listing, customer: User, address: CustomerAddress}  $shop
 */
function placeSnapshotOrder(array $shop): SellerOrder
{
    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $shop['customer']->id,
        addressId: $shop['address']->id,
        paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $shop['listing']->id, 'qty' => 1]],
        expectedTotal: 80000,
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    ));

    return $order->sellerOrders->first();
}

function sellerChangesEverything(SellerProfile $seller): void
{
    $seller->user->update(['email' => 'new-owner@example.com']);
    $seller->update([
        'store_name' => 'Renamed Store',
        'legal_name' => 'Renamed Pvt Ltd',
        'business_type' => 'private_limited',
        'gstin' => '29PQRST6789K1Z2',
        'pan' => 'PQRST6789K',
        'support_phone' => '9000000000',
        'pickup_address_line1' => '99 New Street',
        'pickup_address_line2' => null,
        'pickup_city' => 'Bengaluru',
        'pickup_state' => 'Karnataka',
        'pickup_postal_code' => '560001',
    ]);
}

test('placing an order copies every seller detail onto it, with the PAN encrypted at rest', function () {
    $shop = snapshotShop();
    $so = placeSnapshotOrder($shop);

    $snap = $so->fresh()->sellerSnapshot();
    expect($snap->sellerProfileId)->toBe($shop['seller']->id)
        ->and($snap->storeName)->toBe('Asha Toys')
        ->and($snap->legalName)->toBe('Asha Toys LLP')
        ->and($snap->businessType)->toBe('llp')
        ->and($snap->gstin)->toBe('27ABCDE1234F1Z5')
        ->and($snap->pan)->toBe('ABCDE1234F')
        ->and($snap->email)->toBe('asha@example.com')
        ->and($snap->phone)->toBe('9876543210')
        ->and($snap->pickup->oneLine())->toBe('12 Market Road, Near Bus Stand, Pune, Maharashtra, 411001')
        ->and($snap->takenAt)->not->toBeNull();

    $raw = json_decode((string) DB::table('seller_orders')->where('id', $so->id)->value('seller_snapshot'), true);
    expect($raw['version'])->toBe(1)
        ->and($raw['pan'])->not->toBe('ABCDE1234F')
        ->and($raw['pan'])->not->toContain('ABCDE1234F')
        ->and($raw['pickup']['fingerprint'])->toBe($snap->pickup->fingerprint());

    // The older columns still carry the same values, for reports that read them
    expect($so->seller_store_name)->toBe('Asha Toys')
        ->and($so->seller_gstin)->toBe('27ABCDE1234F1Z5')
        ->and($so->seller_pickup_state)->toBe('Maharashtra');
});

test('after the seller changes everything, the order, its invoice and the courier details keep the old seller', function () {
    $shop = snapshotShop();
    $so = placeSnapshotOrder($shop);

    sellerChangesEverything($shop['seller']);
    $so = $so->fresh();

    expect($so->sellerSnapshot()->gstin)->toBe('27ABCDE1234F1Z5')
        ->and($so->sellerSnapshot()->email)->toBe('asha@example.com')
        ->and($so->invoiceSupplier())->toBe([
            'legal_name' => 'Asha Toys LLP',
            'gstin' => '27ABCDE1234F1Z5',
            'address' => '12 Market Road, Near Bus Stand, Pune, Maharashtra, 411001',
            'state' => 'Maharashtra',
        ]);

    // Issuing the invoice now still freezes the details from the order, not the edited profile
    app(SellerOrderFulfillmentService::class)->getOrCreateInvoiceNumber((string) $so->id);
    expect($so->fresh()->invoice_supplier['legal_name'])->toBe('Asha Toys LLP')
        ->and($so->fresh()->invoice_supplier['gstin'])->toBe('27ABCDE1234F1Z5');

    // The courier collects from where the order was placed
    $details = app(SellerOrderShippingDetailsLookupInterface::class)->getShippingDetails((string) $so->id);
    expect($details->sellerPickup?->addressLine1)->toBe('12 Market Road')
        ->and($details->sellerPickup?->postalCode)->toBe('411001')
        ->and($details->sellerPickup?->gstin)->toBe('27ABCDE1234F1Z5');
});

test('an order placed before snapshots existed falls back to its old columns and the live profile', function () {
    $shop = snapshotShop();
    $so = placeSnapshotOrder($shop);
    DB::table('seller_orders')->where('id', $so->id)->update(['seller_snapshot' => null]);

    $snap = $so->fresh()->sellerSnapshot();
    expect($snap->takenAt)->toBeNull()
        ->and($snap->gstin)->toBe('27ABCDE1234F1Z5')
        ->and($snap->pickup->line1)->toBe('12 Market Road')
        ->and($so->fresh()->invoiceSupplier()['legal_name'])->toBe('Asha Toys LLP');
});

test('each pickup address gets its own courier warehouse, and the same address reuses it', function () {
    $shop = snapshotShop();
    $old = placeSnapshotOrder($shop)->sellerSnapshot()->pickupAddressDto();

    $shop['seller']->update(['pickup_address_line1' => '7 Warehouse Lane', 'pickup_postal_code' => '411002']);
    $new = placeSnapshotOrder($shop)->sellerSnapshot()->pickupAddressDto();

    $registry = app(SellerWarehouseRegistry::class);
    $id = $shop['seller']->id;

    $first = $registry->ensureRegistered($old, 'fake');
    $second = $registry->ensureRegistered($new, 'fake');

    expect($first)->toBe('FAKE-WH-'.$id)
        ->and($second)->toBe('FAKE-WH-'.$id.'-'.substr($new->fingerprint(), 0, 8))
        ->and($registry->ensureRegistered($old, 'fake'))->toBe($first)
        ->and(SellerShippingProfile::where('seller_profile_id', $id)->where('provider', 'fake')->count())->toBe(2);

    // Spacing and case do not make a new warehouse
    $same = new SellerPickupAddressDto(
        sellerProfileId: $id, storeName: 'Asha Toys', phone: '9876543210', email: null,
        addressLine1: '  12  MARKET road ', addressLine2: 'near bus stand', city: 'PUNE', state: 'maharashtra',
        postalCode: '411001', country: 'India', gstin: null,
    );
    expect($registry->ensureRegistered($same, 'fake'))->toBe($first);
});

test('admin can move a package\'s pickup within the same state before it ships; the invoice keeps the original seller', function () {
    Artisan::call('permissions:sync');
    $shop = snapshotShop();
    $so = placeSnapshotOrder($shop);

    $admin = Admin::factory()->create();
    $role = Role::create(['name' => 'Role_'.uniqid(), 'guard_name' => 'admin']);
    $role->syncPermissions([AdminPermissions::ORDERS_VIEW, AdminPermissions::ORDERS_MANAGE]);
    $admin->assignRole($role);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.orders-show', ['order' => $so->order])
        ->assertSeeHtml('data-test="seller-at-order"')
        ->assertSee('Asha Toys LLP')
        ->call('openPickupEdit', $so->id)
        ->assertSet('pickupForm.line1', '12 Market Road')
        ->set('pickupForm.state', 'Karnataka')
        ->set('pickupReason', 'Seller moved the stock')
        ->call('savePickup')
        ->assertHasErrors('pickupForm.state')
        ->set('pickupForm.state', 'Maharashtra')
        ->set('pickupForm.line1', '7 Warehouse Lane')
        ->set('pickupForm.line2', '')
        ->set('pickupForm.postal_code', '411002')
        ->call('savePickup')
        ->assertHasNoErrors()
        ->assertSet('pickupEditSellerOrderId', null);

    $so = $so->fresh();
    expect($so->sellerSnapshot()->pickup->oneLine())->toBe('7 Warehouse Lane, Pune, Maharashtra, 411002')
        ->and($so->sellerSnapshot()->gstin)->toBe('27ABCDE1234F1Z5')
        ->and($so->invoiceSupplier()['address'])->toBe('12 Market Road, Near Bus Stand, Pune, Maharashtra, 411001')
        ->and(AdminActivityLog::where('action', 'order.pickup_changed')->exists())->toBeTrue();
});

test('the pickup cannot change once the package has been handed over', function () {
    $shop = snapshotShop();
    $so = placeSnapshotOrder($shop);
    $so->update(['status' => SellerOrderStatus::Shipped]);

    expect(fn () => app(SellerOrderPickupService::class)->change(
        $so->fresh(),
        new SellerPickupSnapshot(line1: '7 Warehouse Lane', line2: null, city: 'Pune', state: 'Maharashtra', postalCode: '411002'),
        'Seller moved',
    ))->toThrow(DomainException::class);
});

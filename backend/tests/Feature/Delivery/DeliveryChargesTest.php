<?php

use App\Checkout\Services\CheckoutIntentService;
use App\Delivery\DeliveryChargeCalculator;
use App\Delivery\DeliveryLine;
use App\Delivery\Models\DeliveryChargeSetting;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Services\CartService;
use App\Services\UpidGenerator;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/delivery-charges.md (D1)

beforeEach(function () {
    Artisan::call('permissions:sync');
});

function deliveryOn(array $overrides = []): DeliveryChargeSetting
{
    $setting = DeliveryChargeSetting::query()->firstOrNew();
    $setting->fill(['enabled' => true, ...$overrides])->save();

    return $setting;
}

function deliveryLine(int $rupees, int $grams, bool $heavy = false, string $package = 'p'): DeliveryLine
{
    return new DeliveryLine(1, $package, 1, $rupees * 100, $grams, $heavy);
}

/** A seller with one listing of the given price (rupees) and packed weight (kg). */
function deliveryListing(int $rupees, float $kg, string $store = 'Gift Shop', bool $heavy = false): Listing
{
    $brand = Brand::create(['name' => 'B'.uniqid(), 'slug' => 'b-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'C'.uniqid(), 'slug' => 'c-'.uniqid()]);
    $vertical = Vertical::create(['category_id' => $cat->id, 'name' => 'V'.uniqid(), 'hsn_code' => '9405', 'gst_rate' => 18.0, 'is_heavy' => $heavy]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => $store, 'pickup_state' => 'Haryana']);
    $product = Product::create(['vertical_id' => $vertical->id, 'brand_id' => $brand->id, 'title' => 'Item '.uniqid(), 'description' => 'x', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'qc_status' => VariantQcStatus::Approved, 'weight' => $kg]);

    return Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(), 'mrp' => $rupees * 100, 'selling_price' => $rupees * 100, 'stock' => 10, 'status' => ListingStatus::Active]);
}

function deliveryCustomer(): array
{
    $user = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $user->id, 'name' => 'Ravi K', 'phone' => '9876543210', 'pincode' => '800001', 'locality' => 'Boring Road',
        'address_line' => 'Flat 2', 'city' => 'Patna', 'state' => 'Bihar', 'type' => 'home', 'is_default' => true,
    ]);

    return [$user, $address];
}

/**
 * Evaluates a cart checkout and places it with the total checkout showed.
 *
 * @param  list<Listing>  $listings
 * @return array{0: array<string, mixed>, 1: Order}
 */
function deliveryCheckout(array $listings): array
{
    [$user, $address] = deliveryCustomer();
    $service = app(CheckoutIntentService::class);
    $intent = $service->createFromCart($user, array_map(fn (Listing $l) => $service->buildLineSnapshot($l, 1), $listings));
    $eval = $service->evaluateIntent($intent);

    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $user->id, addressId: $address->id, paymentMethod: 'cash_on_delivery',
        lines: array_map(fn (Listing $l) => ['listing_id' => $l->id, 'qty' => 1], $listings),
        expectedTotal: (int) $eval['summary']['payable_total'], idempotencyKey: (string) Str::ulid(),
    ));

    return [$eval, $order];
}

test('packages pay by weight, free delivery covers light parcels only, heavy items always pay', function () {
    deliveryOn();
    $calc = new DeliveryChargeCalculator;

    // ₹165 lamp, 200 g: ₹99, and ₹334 more would make it free
    $lamp = $calc->forPackage('p', [deliveryLine(165, 200)]);
    expect($lamp->chargePaise)->toBe(9900)->and($lamp->freeDelivery)->toBeFalse()->and($lamp->addForFreePaise)->toBe(33400);

    expect($calc->forPackage('p', [deliveryLine(300, 800)])->chargePaise)->toBe(12900)
        ->and($calc->forPackage('p', [deliveryLine(300, 1600)])->chargePaise)->toBe(12900 + 8000)
        // ₹600 of light items at 800 g: free
        ->and($calc->forPackage('p', [deliveryLine(600, 800)])->chargePaise)->toBe(0)
        // ₹650 at 3.2 kg: the first 1 kg is free, the other 2.2 kg is 5 steps of ₹40
        ->and($calc->forPackage('p', [deliveryLine(650, 3200)])->chargePaise)->toBe(20000);

    // A heavy item does not count towards free delivery and pays at least its own charge
    expect($calc->forPackage('p', [deliveryLine(900, 3000, heavy: true)])->chargePaise)->toBe(12900 + 4 * 4000)
        ->and($calc->forPackage('p', [deliveryLine(600, 500), deliveryLine(900, 3000, heavy: true)])->chargePaise)->toBe(12900 + 4 * 4000)
        ->and($calc->forPackage('p', [deliveryLine(300, 200), deliveryLine(900, 3000, heavy: true)])->freeDelivery)->toBeFalse();

    // Each package is charged on its own
    expect($calc->total([deliveryLine(165, 200, package: 'a'), deliveryLine(600, 800, package: 'b')]))->toBe(9900);
});

test('with the switch off every package is free, as before', function () {
    $calc = new DeliveryChargeCalculator;

    expect($calc->enabled())->toBeFalse()
        ->and($calc->total([deliveryLine(165, 200), deliveryLine(10, 9000, heavy: true, package: 'b')]))->toBe(0);

    [$eval, $order] = deliveryCheckout([deliveryListing(165, 0.2)]);
    expect($eval['summary']['delivery_charge'])->toBe(0)->and($eval['summary']['payable_total'])->toBe(16500)
        ->and($order->delivery_fee)->toBe(0)->and($order->grand_total)->toBe(16500);
});

test('the size weight counts when it is more than the packed weight', function () {
    $variant = new ProductVariant(['weight' => 0.2, 'dimensions' => ['length' => 30, 'width' => 20, 'height' => 10]]);
    expect(DeliveryChargeCalculator::unitGrams($variant))->toBe(1200)
        ->and(DeliveryChargeCalculator::unitGrams(new ProductVariant(['weight' => 0.2])))->toBe(200)
        ->and(DeliveryChargeCalculator::unitGrams(new ProductVariant))->toBe(500);
});

test('checkout and the placed order charge the same delivery, per seller package', function () {
    deliveryOn();
    $lamp = deliveryListing(165, 0.2, 'Giftkidukan');
    $toys = deliveryListing(600, 0.8, 'Hero Toys');

    [$eval, $order] = deliveryCheckout([$lamp, $toys]);

    expect($eval['summary']['delivery_charge'])->toBe(9900)
        ->and($eval['summary']['payable_total'])->toBe(16500 + 60000 + 9900)
        ->and(collect($eval['summary']['delivery_packages'])->firstWhere('seller_name', 'Giftkidukan')['add_for_free'])->toBe(33400);

    expect($order->delivery_fee)->toBe(9900)->and($order->grand_total)->toBe(86400);
    $packages = $order->sellerOrders()->withoutGlobalScopes()->get()->keyBy('seller_profile_id');
    expect($packages[$lamp->seller_profile_id]->delivery_fee)->toBe(9900)
        ->and($packages[$lamp->seller_profile_id]->grand_total)->toBe(16500) // the package's own total stays the items (D2)
        ->and($packages[$toys->seller_profile_id]->delivery_fee)->toBe(0);

    // D2: the lamp seller's settlement carries the delivery charge, less TCS and TDS
    $settlement = SellerOrderSettlement::forSellerOrder((string) $packages[$lamp->seller_profile_id]->id)->first();
    if ($settlement !== null) {
        expect(SellerLedgerEntry::where('seller_order_id', $settlement->seller_order_id)->where('type', LedgerEntryType::DeliveryCharge)->value('amount'))->toBe(9900)
            ->and($settlement->gross_amount)->toBe(16500 + 9900);
    }
});

test('an order is refused if delivery changed since checkout showed the total', function () {
    $lamp = deliveryListing(165, 0.2);
    [$user, $address] = deliveryCustomer();
    deliveryOn();

    expect(fn () => app(OrderService::class)->place(new PlaceOrderData(
        userId: $user->id, addressId: $address->id, paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $lamp->id, 'qty' => 1]], expectedTotal: 16500, idempotencyKey: (string) Str::ulid(),
    )))->toThrow(DomainException::class, 'Price has changed');
});

test('the cart and checkout show the delivery charge and how much more brings free delivery', function () {
    deliveryOn();
    $lamp = deliveryListing(165, 0.2, 'Giftkidukan');
    [$user] = deliveryCustomer();
    $this->actingAs($user);

    app(CartService::class)->add($lamp->id, 1);
    $view = app(CartService::class)->view();
    expect($view['delivery_charge'])->toBe(9900)->and($view['payable_total'])->toBe(26400);

    Livewire::test('pages::storefront.cart')
        ->assertSeeHtml('data-test="delivery-charge-total"')->assertSee('₹99')
        ->assertSee('Add ₹334 more for free delivery')->assertSee('₹264');

    $service = app(CheckoutIntentService::class);
    $intent = $service->createFromCart($user, [$service->buildLineSnapshot($lamp, 1)]);
    Livewire::test('pages::storefront.checkout-summary', ['intent' => $intent->id])
        ->assertSeeHtml('data-test="delivery-charge-total"')->assertSee('₹264');
});

test('admin sets the delivery charges and sees what packages would pay', function () {
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Shipping '.uniqid(), 'admin');
    $role->givePermissionTo([AdminPermissions::SHIPPING_VIEW, AdminPermissions::SHIPPING_MANAGE]);
    $admin->assignRole($role);

    Livewire::actingAs($admin->fresh(), 'admin')->test('pages::admin.delivery-charges')
        ->assertSeeHtml('data-test="delivery-examples"')->assertSee('₹99')
        ->set('first_slab_rupees', '79')->assertSee('₹79')
        ->set('second_slab_grams', '400')->call('save')->assertHasErrors('second_slab_grams')
        ->set('second_slab_grams', '1000')->set('enabled', true)->set('free_above_rupees', '')->call('save')->assertHasNoErrors();

    $s = DeliveryChargeSetting::current();
    expect($s->enabled)->toBeTrue()->and($s->first_slab_paise)->toBe(7900)->and($s->free_above_paise)->toBeNull();
    expect((new DeliveryChargeCalculator)->forPackage('p', [deliveryLine(5000, 800)])->chargePaise)->toBe(12900); // never free

    // Viewing needs shipping.view; saving needs shipping.manage
    $viewer = Admin::factory()->create(['is_active' => true]);
    $viewRole = Role::findOrCreate('Ship view '.uniqid(), 'admin');
    $viewRole->givePermissionTo([AdminPermissions::SHIPPING_VIEW]);
    $viewer->assignRole($viewRole);
    Livewire::actingAs($viewer->fresh(), 'admin')->test('pages::admin.delivery-charges')->call('save')->assertForbidden();
});

test('a vertical can be marked heavy', function () {
    $admin = Admin::factory()->create(['is_active' => true]);
    $admin->assignRole('Super Admin');
    $cat = Category::create(['name' => 'Furniture', 'slug' => 'furniture-'.uniqid()]);
    $vertical = Vertical::create(['category_id' => $cat->id, 'name' => 'Kids Chairs', 'hsn_code' => '9401', 'gst_rate' => 18.0]);

    Livewire::actingAs($admin->fresh(), 'admin')->test('pages::admin.catalog.verticals')
        ->call('openEditModal', $vertical->id)->set('is_heavy', true)->call('saveVertical')->assertHasNoErrors();

    expect($vertical->fresh()->is_heavy)->toBeTrue();
});

test('the product page shows what delivery costs', function () {
    $listing = deliveryListing(165, 0.2);
    $product = $listing->variant->product;

    $url = route('product.show', ['slug' => $product->slug, 'upid' => $listing->variant->upid]);
    $this->get($url)->assertOk()->assertDontSee('data-test="product-delivery-note"', false);

    DeliveryChargeSetting::query()->firstOrNew()->fill(['enabled' => true])->save();
    $this->get($url)->assertOk()->assertSee('Delivery ₹99 · free on ₹499+ from this seller');
});

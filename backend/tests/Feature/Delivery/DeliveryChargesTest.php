<?php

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
use App\Services\UpidGenerator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;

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

test('the size weight counts when it is more than the packed weight', function () {
    $variant = new ProductVariant(['weight' => 0.2, 'dimensions' => ['length' => 30, 'width' => 20, 'height' => 10]]);
    expect(DeliveryChargeCalculator::unitGrams($variant))->toBe(1200)
        ->and(DeliveryChargeCalculator::unitGrams(new ProductVariant(['weight' => 0.2])))->toBe(200)
        ->and(DeliveryChargeCalculator::unitGrams(new ProductVariant))->toBe(500);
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

test('a vertical can be marked heavy', function () {
    $admin = Admin::factory()->create(['is_active' => true]);
    $admin->assignRole('Super Admin');
    $cat = Category::create(['name' => 'Furniture', 'slug' => 'furniture-'.uniqid()]);
    $vertical = Vertical::create(['category_id' => $cat->id, 'name' => 'Kids Chairs', 'hsn_code' => '9401', 'gst_rate' => 18.0]);

    Livewire::actingAs($admin->fresh(), 'admin')->test('pages::admin.catalog.verticals')
        ->call('openEditModal', $vertical->id)->set('is_heavy', true)->call('saveVertical')->assertHasNoErrors();

    expect($vertical->fresh()->is_heavy)->toBeTrue();
});

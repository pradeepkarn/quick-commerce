<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Mail\CustomerOrderConfirmationMail;
use App\Mail\SellerNewOrderMail;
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
use App\Orders\Enums\OrderStatus;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Services\UpidGenerator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function setupOrderTestCatalog(): array
{
    $brand = Brand::create(['name' => 'ToyCraft', 'slug' => 'toycraft-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Action Figures', 'slug' => 'action-figures-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 18.0]);

    $sellerUser = User::factory()->create();
    $seller = SellerProfile::factory()->create([
        'user_id' => $sellerUser->id,
        'status' => SellerStatus::Approved,
        'store_name' => 'Hero Toys',
        'gstin' => '29ABCDE1234F1Z5',
        'pickup_state' => 'Karnataka',
    ]);

    $product = Product::create([
        'vertical_id' => $vert->id,
        'brand_id' => $brand->id,
        'title' => 'Superhero Figure',
        'slug' => 'superhero-figure-'.uniqid(),
        'description' => 'Quality collectible figure',
        'qc_status' => ProductQcStatus::Approved,
    ]);

    $image = ProductImage::create([
        'product_id' => $product->id,
        'path' => 'products/superhero.jpg',
        'is_primary' => true,
        'status' => ProductImageStatus::Live,
        'sort_order' => 1,
    ]);

    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => ['color' => 'blue', 'size' => 'm'],
        'attribute_snapshot' => [
            'color' => ['value' => 'blue', 'label' => 'Blue'],
            'size' => ['value' => 'm', 'label' => 'M'],
        ],
        'qc_status' => VariantQcStatus::Approved,
    ]);

    $listing = Listing::create([
        'seller_profile_id' => $seller->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-'.uniqid(),
        'mrp' => 200000,          // ₹2,000
        'selling_price' => 149900, // ₹1,499
        'stock' => 10,
        'status' => ListingStatus::Active,
    ]);

    return compact('brand', 'cat', 'vert', 'sellerUser', 'seller', 'product', 'image', 'variant', 'listing');
}

function createCustomerWithAddress(): array
{
    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id,
        'name' => 'Rahul Sharma',
        'phone' => '9876543210',
        'pincode' => '560001',
        'locality' => 'MG Road',
        'address_line' => 'Flat 402, Sunshine Apts',
        'city' => 'Bengaluru',
        'state' => 'Karnataka',
        'landmark' => 'Near Metro Station',
        'type' => 'home',
        'is_default' => true,
    ]);

    return compact('customer', 'address');
}

test('cannot place order with address belonging to another user', function () {
    $ctx = setupOrderTestCatalog();
    ['customer' => $customer] = createCustomerWithAddress();
    ['address' => $otherAddress] = createCustomerWithAddress(); // Belongs to different user

    $orderService = app(OrderService::class);
    $placeData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $otherAddress->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 149900,
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    );

    expect(fn () => $orderService->place($placeData))
        ->toThrow(DomainException::class, 'The selected delivery address does not belong to your account.');
});

test('price change guard rejects order placement if expected total does not match live total', function () {
    $ctx = setupOrderTestCatalog();
    ['customer' => $customer, 'address' => $address] = createCustomerWithAddress();

    $orderService = app(OrderService::class);
    $placeData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 100000, // Stale price: ₹1,000 instead of live ₹1,499
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    );

    expect(fn () => $orderService->place($placeData))
        ->toThrow(DomainException::class, 'Price has changed since your checkout session started.');
});

test('order placement is idempotent on duplicate submission with same idempotency key', function () {
    $ctx = setupOrderTestCatalog();
    ['customer' => $customer, 'address' => $address] = createCustomerWithAddress();

    $orderService = app(OrderService::class);
    $idempotencyKey = (string) Str::ulid();

    $placeData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 149900,
        idempotencyKey: $idempotencyKey,
        source: 'cart',
    );

    // First call
    $order1 = $orderService->place($placeData);
    expect($ctx['listing']->fresh()->stock)->toBe(9);

    // Second call with identical key
    $order2 = $orderService->place($placeData);

    expect($order2->id)->toBe($order1->id);
    expect($order2->order_number)->toBe($order1->order_number);
    // Stock must NOT be decremented again
    expect($ctx['listing']->fresh()->stock)->toBe(9);
    // Only 1 order exists in database
    expect(Order::where('checkout_intent_id', $idempotencyKey)->count())->toBe(1);
});

test('seller cannot purchase their own listing', function () {
    $ctx = setupOrderTestCatalog();
    // Use seller user to create address
    $address = CustomerAddress::create([
        'user_id' => $ctx['sellerUser']->id,
        'name' => 'Seller Buyer',
        'phone' => '9876543210',
        'pincode' => '560001',
        'locality' => 'MG Road',
        'address_line' => 'Flat 1',
        'city' => 'Bengaluru',
        'state' => 'Karnataka',
        'type' => 'home',
        'is_default' => true,
    ]);

    $orderService = app(OrderService::class);
    $placeData = new PlaceOrderData(
        userId: $ctx['sellerUser']->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 149900,
        idempotencyKey: (string) Str::ulid(),
        source: 'buy_now',
    );

    expect(fn () => $orderService->place($placeData))
        ->toThrow(DomainException::class, 'You cannot purchase your own listings.');
});

test('order placement rejects unapproved variant or inactive listing', function () {
    $ctx = setupOrderTestCatalog();
    ['customer' => $customer, 'address' => $address] = createCustomerWithAddress();

    $ctx['listing']->update(['status' => ListingStatus::Inactive]);

    $orderService = app(OrderService::class);
    $placeData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 149900,
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    );

    expect(fn () => $orderService->place($placeData))
        ->toThrow(DomainException::class, 'no longer available');
});

test('queued mailables: customer confirmation and seller notification are queued after commit', function () {
    Mail::fake();

    $ctx = setupOrderTestCatalog();
    ['customer' => $customer, 'address' => $address] = createCustomerWithAddress();

    $orderService = app(OrderService::class);
    $placeData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 149900,
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    );

    $order = $orderService->place($placeData);

    Mail::assertQueued(CustomerOrderConfirmationMail::class, function ($mail) use ($customer, $order) {
        return $mail->hasTo($customer->email) && $mail->order->id === $order->id;
    });

    Mail::assertQueued(SellerNewOrderMail::class, function ($mail) use ($ctx) {
        return $mail->hasTo($ctx['sellerUser']->email);
    });
});

test('price change blocks placement until reconfirmed with live price', function () {
    $ctx = setupOrderTestCatalog();
    ['customer' => $customer, 'address' => $address] = createCustomerWithAddress();

    $orderService = app(OrderService::class);
    $idempotencyKey = (string) Str::ulid();

    // 1. Stale price: ₹1,000 expected but listing is ₹1,499
    $stalePlaceData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 100000, // Stale: ₹1,000
        idempotencyKey: $idempotencyKey,
        source: 'cart',
    );

    expect(fn () => $orderService->place($stalePlaceData))
        ->toThrow(DomainException::class, 'Price has changed since your checkout session started. Live total is ₹1,499.');

    // No order was created
    expect(Order::where('checkout_intent_id', $idempotencyKey)->exists())->toBeFalse();

    // 2. Reconfirmed with the live price: ₹1,499 -> succeeds!
    $reconfirmedPlaceData = new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [
            ['listing_id' => $ctx['listing']->id, 'qty' => 1],
        ],
        expectedTotal: 149900, // Live: ₹1,499
        idempotencyKey: $idempotencyKey,
        source: 'cart',
    );

    $order = $orderService->place($reconfirmedPlaceData);
    expect($order)->toBeInstanceOf(Order::class);
    expect($order->grand_total)->toBe(149900);
    expect($order->status)->toBe(OrderStatus::Placed);
});

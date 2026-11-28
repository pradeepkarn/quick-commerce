<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\NetQuantityUnit;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Models\OrderItem;
use App\Orders\Services\OrderService;
use Illuminate\Support\Str;
use Livewire\Livewire;

function declaredProductPage(Product $product)
{
    $product = $product->fresh(['variants']);

    return Livewire::test('pages::storefront.product-show', ['slug' => $product->slug, 'upid' => $product->variants->first()->upid]);
}

/**
 * A buyable product whose seller has declared it.
 *
 * @param  array<string, mixed>  $declaration
 */
function declaredProduct(array $declaration = []): Product
{
    $product = makeSearchableProduct(['title' => 'Wooden Train', 'mrp' => 80000, 'selling_price' => 60000]);
    $product->forceFill(['generic_name' => 'Pull along toy', 'net_quantity' => 1, 'net_quantity_unit' => NetQuantityUnit::Count])->save();
    SellerProductDeclaration::factory()->create([
        'seller_profile_id' => $product->listings()->first()->seller_profile_id,
        'product_id' => $product->id,
        ...$declaration,
    ]);

    return $product->fresh();
}

function orderOf(Product $product): void
{
    $listing = $product->listings()->first();
    $user = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $user->id, 'name' => 'Asha', 'phone' => '9876543210', 'pincode' => '400001', 'locality' => 'Colaba',
        'address_line' => '1 Fort St', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'type' => 'home', 'is_default' => true,
    ]);

    app(OrderService::class)->place(new PlaceOrderData(
        userId: $user->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 1]],
        expectedTotal: (int) $listing->selling_price,
        idempotencyKey: (string) Str::ulid(),
    ));
}

test('unit sale price is MRP per standard unit, or per smaller unit for small packs', function (int $mrp, string $quantity, NetQuantityUnit $unit, string $expected) {
    expect(NetQuantityUnit::unitSalePrice($mrp, $quantity, $unit))->toBe($expected);
})->with([
    'large pack, in kg' => [100000, '2', NetQuantityUnit::Kilogram, '₹500.00 per kg'],
    'grams adding up to a kg' => [100000, '2000', NetQuantityUnit::Gram, '₹500.00 per kg'],
    'small pack, in grams' => [25000, '500', NetQuantityUnit::Gram, '₹0.50 per g'],
    'half a kg counts as a small pack' => [25000, '0.5', NetQuantityUnit::Kilogram, '₹0.50 per g'],
    'litres' => [30000, '1.5', NetQuantityUnit::Litre, '₹200.00 per l'],
    'small pack, in ml' => [9900, '100', NetQuantityUnit::Millilitre, '₹0.99 per ml'],
    'metres' => [50000, '200', NetQuantityUnit::Centimetre, '₹250.00 per m'],
    'small pack, in cm' => [5000, '50', NetQuantityUnit::Centimetre, '₹1.00 per cm'],
    'square metres' => [90000, '3', NetQuantityUnit::SquareMetre, '₹300.00 per m²'],
    'pieces' => [80000, '4', NetQuantityUnit::Count, '₹200.00 per piece'],
    'pairs' => [80000, '2', NetQuantityUnit::Pair, '₹400.00 per pair'],
]);

test('unit sale price is left out without a usable net quantity', function () {
    expect(NetQuantityUnit::unitSalePrice(100000, null, NetQuantityUnit::Gram))->toBeNull()
        ->and(NetQuantityUnit::unitSalePrice(100000, '0', NetQuantityUnit::Gram))->toBeNull()
        ->and(NetQuantityUnit::unitSalePrice(100000, '5', null))->toBeNull();
});

test('the product page shows the country of origin and the full declarations', function () {
    $product = declaredProduct([
        'country_of_origin' => 'VN',
        'importer_name' => 'Asha Imports',
        'importer_address' => '12 Market Road, Pune',
        'packer_name' => 'Quick Pack',
        'packer_address' => '4 Dock Lane, Thane',
    ]);

    declaredProductPage($product)
        ->assertSee('Country of origin:')
        ->assertSee('Manufacturing, packaging and import info')
        ->assertSee('Pull along toy')
        ->assertSee('1 N')
        ->assertSee('MRP (inclusive of all taxes)')
        ->assertSee('₹800.00')
        ->assertSee('₹800.00 per piece')
        ->assertSee('Vietnam')
        ->assertSee('Toy Works Pvt Ltd, Plot 42, MIDC Industrial Area, Mumbai 400093')
        ->assertSee('Quick Pack, 4 Dock Lane, Thane')
        ->assertSee('Asha Imports, 12 Market Road, Pune')
        ->assertSee('Consumer care')
        ->assertSee(brand_name().' customer support')
        ->assertDontSee('care@toyworks.example')
        ->assertDontSee('1800 000 0000');
});

test('an undeclared listing shows what is known and leaves out the rest', function () {
    $product = makeSearchableProduct(['title' => 'Wooden Train', 'mrp' => 80000]);
    $product->forceFill(['generic_name' => 'Pull along toy', 'net_quantity' => 1, 'net_quantity_unit' => NetQuantityUnit::Count])->save();

    declaredProductPage($product)
        ->assertSee('Pull along toy')
        ->assertSee('₹800.00 per piece')
        ->assertDontSee('Country of origin')
        ->assertDontSee('Manufacturer')
        ->assertSee(brand_name().' customer support');
});

test('the declarations belong to the seller whose listing is shown', function () {
    $product = declaredProduct(['manufacturer_name' => 'Costlier Seller Maker']);
    $other = SellerProfile::factory()->create(['status' => 'approved']);
    $listing = $product->listings()->first();

    Listing::factory()->create([
        'product_variant_id' => $listing->product_variant_id,
        'seller_profile_id' => $other->id,
        'status' => 'active',
        'mrp' => $listing->mrp,
        'selling_price' => (int) $listing->selling_price - 1000,
        'stock' => 5,
    ]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $other->id, 'product_id' => $product->id, 'manufacturer_name' => 'Cheaper Seller Maker']);

    declaredProductPage($product)
        ->assertSee('Cheaper Seller Maker')
        ->assertDontSee('Costlier Seller Maker');
});

test('an order keeps what was declared, and later changes do not touch it', function () {
    $product = declaredProduct(['country_of_origin' => 'CN', 'importer_name' => 'Asha Imports', 'bis_licence' => 'CM/L-1234567']);
    orderOf($product);

    $snapshot = OrderItem::sole()->declaration;
    expect($snapshot['country_of_origin'])->toBe('CN')
        ->and($snapshot['manufacturer_name'])->toBe('Toy Works Pvt Ltd')
        ->and($snapshot['importer_name'])->toBe('Asha Imports')
        ->and($snapshot['bis_licence'])->toBe('CM/L-1234567')
        ->and($snapshot['generic_name'])->toBe('Pull along toy')
        ->and($snapshot['net_quantity'])->toBe('1 N')
        ->and($snapshot['declared_at'])->not->toBeNull();

    SellerProductDeclaration::sole()->update(['country_of_origin' => 'IN']);
    $product->forceFill(['generic_name' => 'Renamed'])->save();

    expect(OrderItem::sole()->fresh()->declaration)->toBe($snapshot);
});

test('an order of an undeclared product records that nothing was declared', function () {
    $product = makeSearchableProduct(['title' => 'Wooden Train']);
    orderOf($product);

    expect(OrderItem::sole()->declaration['country_of_origin'])->toBeNull()
        ->and(OrderItem::sole()->declaration['declared_at'])->toBeNull();
});

test('customers do not see the snapshot, and staff do', function () {
    $product = declaredProduct(['country_of_origin' => 'CN', 'importer_name' => 'Asha Imports']);
    orderOf($product);
    $order = OrderItem::sole()->sellerOrder->order;

    Livewire::actingAs(Admin::factory()->superAdmin()->create(), 'admin')
        ->test('pages::admin.orders-show', ['order' => $order])
        ->assertSee('Declared when ordered')
        ->assertSee('China')
        ->assertSee('Asha Imports');

    Livewire::actingAs(User::findOrFail($order->user_id))
        ->test('pages::storefront.order-show', ['order' => $order->order_number])
        ->assertSee('Wooden Train')
        ->assertDontSee('Declared when ordered')
        ->assertDontSee('Asha Imports');
});

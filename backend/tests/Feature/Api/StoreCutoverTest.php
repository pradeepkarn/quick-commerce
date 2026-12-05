<?php

use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Search\Contracts\SearchIndexerInterface;
use App\Services\CustomerApiTokenService;
use App\Stores\Enums\DeliveryMode;
use App\Stores\Services\OpeningHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;

test('serviceability prefers open cover, reports overnight closed fallback and ignores hidden stores', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 19:00 UTC')); // Monday 00:30 IST
    $closed = Store::factory()->create(['lat' => 28.57, 'lng' => 77.32, 'is_open' => false]);
    $hours = OpeningHours::fromForm(['sun' => '22:00-01:00']);
    $merchant = SellerProfile::factory()->approved()->create();
    $open = Store::factory()->create(['merchant_id' => $merchant->id, 'lat' => 28.571, 'lng' => 77.32, 'opening_hours' => $hours]);
    Store::factory()->create(['lat' => 28.57, 'lng' => 77.32, 'archived_at' => now()]);

    $endpoint = '/api/v1/customer/serviceability';
    $this->getJson($endpoint.'?lat=100&lng=0')->assertUnprocessable();
    $this->getJson($endpoint.'?lat=28.57&lng=77.32')->assertOk()
        ->assertJsonPath('data.store.id', $open->id)->assertJsonPath('data.isOpen', true)
        ->assertJsonPath('data.store.opensAt', '22:00')->assertJsonPath('data.store.closesAt', '01:00')
        ->assertJsonPath('data.etaMinutes', 6);

    $merchant->update(['status' => SellerStatus::Suspended]);
    $this->getJson($endpoint.'?lat=28.57&lng=77.32')->assertOk()
        ->assertJsonPath('data.store.id', $closed->id)->assertJsonPath('data.serviceable', true)
        ->assertJsonPath('data.isOpen', false)->assertJsonPath('data.etaMinutes', null);
    $this->getJson($endpoint.'?lat=0&lng=0')->assertOk()
        ->assertJsonPath('data.serviceable', false)->assertJsonPath('data.store', null);
});

test('nearby lists open covering stores nearest first with an ETA and hides closed and hidden ones', function () {
    $far = Store::factory()->create(['lat' => 28.58, 'lng' => 77.32, 'delivery_radius_m' => 3500]);
    $near = Store::factory()->create(['lat' => 28.571, 'lng' => 77.32, 'delivery_radius_m' => 3500]);
    Store::factory()->create(['lat' => 28.57, 'lng' => 77.32, 'is_open' => false]);
    Store::factory()->create(['lat' => 28.57, 'lng' => 77.32, 'archived_at' => now()]);
    Store::factory()->create(['lat' => 28.70, 'lng' => 77.32, 'delivery_radius_m' => 3500]);

    $endpoint = '/api/v1/customer/stores/nearby';
    $this->getJson($endpoint.'?lng=77.32')->assertUnprocessable();
    $this->getJson($endpoint.'?lat=28.57&lng=77.32')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $near->id)->assertJsonPath('data.1.id', $far->id)
        ->assertJsonStructure(['data' => [['id', 'name', 'location' => ['lat', 'lng'], 'opensAt', 'closesAt', 'etaMinutes']]]);
    $this->getJson($endpoint.'?lat=0&lng=0')->assertOk()->assertJsonCount(0, 'data');
});

test('catalogue search and carts take stock and price from the selected store', function () {
    $primary = Store::factory()->create(['delivery_radius_m' => 3500]);
    $second = Store::factory()->create();
    $secondaryMerchant = SellerProfile::findOrFail($second->merchant_id);
    $product = makeSearchableProduct(['title' => 'Test apples', 'selling_price' => 7000, 'stock' => 10], SellerProfile::findOrFail($primary->merchant_id), $primary);
    $variant = $product->variants()->firstOrFail();
    Listing::factory()->create([
        'store_id' => $second->id, 'seller_profile_id' => $secondaryMerchant->id, 'product_variant_id' => $variant->id,
        'selling_price' => 4000, 'mrp' => 8000, 'stock' => 0,
    ]);
    $other = makeSearchableProduct(['title' => 'Test oranges'], $secondaryMerchant, $second);
    $product->forceFill(['buy_box_listing_id' => null, 'min_price' => null, 'in_stock' => false])->saveQuietly();
    app(SearchIndexerInterface::class)->index($product->id);

    $api = '/api/v1/customer';
    $this->withHeaders(['X-Store-Id' => $primary->id, 'X-Device-Id' => 'guest-a']);
    $this->getJson("$api/search?q=test")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.defaultVariant.price', 7000);
    $this->getJson("$api/search/suggest?q=test")->assertOk()->assertJsonCount(1, 'data.products');
    $this->getJson("$api/products/{$other->id}")->assertNotFound();
    $this->putJson("$api/cart/items/{$variant->id}", ['qty' => 1])->assertOk()->assertJsonPath('data.bill.itemsTotal', 7000);
    $this->withHeader('X-Store-Id', $second->id)->getJson("$api/products/{$product->id}")->assertOk()
        ->assertJsonPath('data.variants.0.price', 4000)->assertJsonPath('data.variants.0.inStock', false);
    $this->getJson("$api/cart")->assertOk()->assertJsonCount(0, 'data.items');
    $this->withHeader('X-Store-Id', $primary->id)->getJson("$api/cart")->assertOk()->assertJsonCount(1, 'data.items');
});

test('price and relevance cursors page inside the selected store', function (string $sort) {
    $store = Store::factory()->create();
    $other = Store::factory()->create();
    $merchant = SellerProfile::findOrFail($store->merchant_id);
    foreach (range(1, 25) as $number) {
        makeSearchableProduct(['title' => "Test market item {$number}", 'selling_price' => 1000 + $number], $merchant, $store);
    }
    $base = "/api/v1/customer/search?q=test&sort={$sort}";
    $first = $this->withHeader('X-Store-Id', $store->id)->getJson($base)->assertOk()->assertJsonCount(24, 'data');
    $next = $base.'&cursor='.urlencode($first->json('nextCursor'));
    $second = $this->getJson($next)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('nextCursor', null);
    expect(array_column($first->json('data'), 'id'))->not->toContain($second->json('data.0.id'));
    $this->withHeader('X-Store-Id', $other->id)->getJson($next)->assertUnprocessable();
})->with(['price_asc', 'relevance', 'discount']);

test('checkout uses the store fee rules and rejects closed and out of area orders before payment', function () {
    $store = Store::factory()->create(['delivery_mode' => DeliveryMode::OwnRiders, 'delivery_radius_m' => 3500, 'min_order_paise' => 10000,
        'delivery_fee_paise' => 300, 'free_delivery_from_paise' => null, 'small_cart_below_paise' => null, 'handling_fee_paise' => 100]);
    $merchant = SellerProfile::findOrFail($store->merchant_id);
    $product = makeSearchableProduct(['selling_price' => 8000, 'stock' => 4], $merchant, $store);
    $variant = $product->variants()->firstOrFail();
    $customer = User::factory()->create();
    $token = app(CustomerApiTokenService::class)->issue($customer, 'Store checkout')['plain'];
    $this->withToken($token)->withHeader('X-Store-Id', $store->id);
    Http::fake();

    $api = '/api/v1/customer';
    $cart = $this->putJson("$api/cart/items/{$variant->id}", ['qty' => 1])->assertOk()
        ->assertJsonPath('data.bill.grandTotal', 8400)->assertJsonPath('data.canCheckout', false);
    $address = $this->postJson("$api/addresses", [
        'label' => 'home', 'houseDetails' => '2, Park House', 'area' => 'Sector 21', 'city' => 'Noida', 'state' => 'Uttar Pradesh',
        'postalCode' => '201301', 'location' => ['lat' => 28.57, 'lng' => 77.32], 'receiverName' => 'Asha', 'receiverPhone' => '9876543210',
    ])->assertCreated()->json('data.id');
    $body = ['cartVersion' => $cart->json('data.version'), 'addressId' => (string) $address, 'paymentMethod' => 'upi'];
    $this->postJson("$api/orders", $body)->assertUnprocessable();
    $body['cartVersion'] = $this->putJson("$api/cart/items/{$variant->id}", ['qty' => 2])->assertOk()->json('data.version');
    $store->forceFill(['is_open' => false])->save();
    $this->postJson("$api/orders", $body)->assertConflict();
    $store->forceFill(['is_open' => true])->save();
    $customer->addresses()->whereKey($address)->update(['lat' => 0, 'lng' => 0]);
    $this->postJson("$api/orders", $body)->assertUnprocessable();
    Http::assertNothingSent();
    expect(CustomerOrder::count())->toBe(0)->and($variant->listings()->sole()->stock)->toBe(4);

    $customer->addresses()->whereKey($address)->update(['lat' => 28.57, 'lng' => 77.32]);
    $body['paymentMethod'] = 'cod';
    $this->postJson("$api/orders", $body)->assertCreated();
    $order = CustomerOrder::sole();
    expect($order->merchant_id)->toBe($merchant->id)->and($order->store_id)->toBe($store->id)
        ->and($order->grand_total)->toBe(16400)->and($order->delivery_mode)->toBe('own_rider');
    $store->forceFill(['delivery_mode' => DeliveryMode::Shadowfax])->save(); // a later change affects new orders only
    expect($order->fresh()->delivery_mode)->toBe('own_rider');
    $listing = $variant->listings()->sole();
    $listing->update(['status' => ListingStatus::Inactive]);
    $listing->delete();
    $store->forceFill(['is_open' => false])->save();
    $this->postJson("$api/orders/{$order->id}/cancel", ['reasonCode' => 'changed_mind'])->assertOk();
    expect(Listing::withTrashed()->findOrFail($listing->id)->stock)->toBe(4);
});

test('the database rejects a listing with a store owned by a different merchant', function () {
    $store = Store::factory()->create();
    $other = SellerProfile::factory()->approved()->create();
    expect(fn () => Listing::factory()->create(['store_id' => $store->id, 'seller_profile_id' => $other->id]))
        ->toThrow(QueryException::class);
});

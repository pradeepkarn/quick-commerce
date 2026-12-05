<?php

use App\Coupons\Enums\CouponStatus;
use App\Coupons\Enums\DiscountType;
use App\Coupons\Enums\RedemptionStatus;
use App\Coupons\Models\Coupon;
use App\Coupons\Models\CouponRedemption;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\User;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use App\Services\CustomerApiTokenService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// Coupons in the app cart (Coupons module): checked on every cart view, redeemed with the order, released when it is
// cancelled. Unpaid online orders expire the same way.

beforeEach(function () {
    config([
        'catalog.declarations_required_from' => null,
        'payments.gateways.razorpay.test.key_id' => 'rzp_test_app',
        'payments.gateways.razorpay.test.key_secret' => 'secret',
        'payments.gateways.razorpay.webhook_secret' => 'whsec',
    ]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentSetting::create(['cod_enabled' => true, 'online_enabled' => true, 'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    Http::fake(['api.razorpay.com/v1/orders' => fn (HttpRequest $r) => Http::response(['id' => 'order_CPN1', 'amount' => $r['amount'], 'currency' => 'INR'])]);

    $this->customer = User::factory()->create(['phone' => '9876500000']);
    $this->token = app(CustomerApiTokenService::class)->issue($this->customer, 'Test phone')['plain'];
    $this->product = makeSearchableProduct(['selling_price' => 25000, 'mrp' => 30000, 'stock' => 10]);
    $this->variantId = $this->product->variants()->first()->id;
    $this->api = fn () => $this->withToken($this->token)->withHeader('X-Store-Id', $this->product->variants()->firstOrFail()->listings()->firstOrFail()->store_id);

    $this->coupon = Coupon::create([
        'code' => 'FIFTY', 'name' => '₹50 off', 'description' => 'On orders of ₹300 or more', 'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Fixed, 'discount_value' => 5000, 'min_order_amount' => 30000, 'usage_limit_per_user' => 1,
    ]);
});

function couponCart($test, int $qty = 2): array
{
    return ($test->api)()->putJson("/api/v1/customer/cart/items/{$test->variantId}", ['qty' => $qty])->assertOk()->json('data');
}

function couponAddress($test): string
{
    return (string) ($test->api)()->postJson('/api/v1/customer/addresses', [
        'label' => 'home', 'houseDetails' => '4, Lake View', 'area' => 'Sector 18', 'city' => 'Noida', 'state' => 'Uttar Pradesh',
        'postalCode' => '201301', 'location' => ['lat' => 28.57, 'lng' => 77.32], 'receiverName' => 'Ravi', 'receiverPhone' => '9876500000',
    ])->assertCreated()->json('data.id');
}

test('a working coupon goes on the bill as a discount', function () {
    $before = couponCart($this);

    $cart = ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'fifty'])->assertOk()->json('data');

    $line = collect($cart['bill']['lines'])->firstWhere('code', 'coupon');
    expect($cart['coupon'])->toBe(['code' => 'FIFTY', 'title' => '₹50 off', 'discount' => 5000])
        ->and($line['amount'])->toBe(-5000)
        ->and($cart['bill']['grandTotal'])->toBe($before['bill']['grandTotal'] - 5000)
        ->and($cart['bill']['totalSavings'])->toBe($before['bill']['totalSavings'] + 5000)
        ->and($cart['version'])->toBeGreaterThan($before['version']);
});

test('an unknown code, or a cart below the minimum, is refused with the reason', function () {
    couponCart($this, 1);

    ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'NOPE'])->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => ['code']]]);
    ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'FIFTY'])->assertStatus(422)
        ->assertJsonPath('error.fields.code.0', fn (string $m) => str_contains($m, '₹300'));
});

test('a coupon that stops working when the cart shrinks drops off the bill, with a note', function () {
    couponCart($this);
    ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'FIFTY'])->assertOk();

    $cart = couponCart($this, 1);

    expect($cart['coupon'])->toBeNull()
        ->and(collect($cart['bill']['lines'])->firstWhere('code', 'coupon'))->toBeNull()
        ->and(implode(' ', $cart['nudges']))->toContain('FIFTY');
});

test('the offers list says which coupons work on this cart', function () {
    couponCart($this, 1);
    $offers = ($this->api)()->getJson('/api/v1/customer/coupons')->assertOk()->json('data');
    expect($offers[0])->toMatchArray(['code' => 'FIFTY', 'applicable' => false]);

    couponCart($this, 2);
    expect(($this->api)()->getJson('/api/v1/customer/coupons')->json('data.0.applicable'))->toBeTrue();
});

test('placing the order uses the coupon up; cancelling gives it back', function () {
    couponCart($this);
    $cart = ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'FIFTY'])->assertOk()->json('data');
    $addressId = couponAddress($this);

    $orderId = ($this->api)()->postJson('/api/v1/customer/orders', [
        'cartVersion' => ($this->api)()->getJson('/api/v1/customer/cart')->json('data.version'), 'addressId' => $addressId, 'paymentMethod' => 'cod',
    ])->assertCreated()->json('data.order.id');

    $redemption = CouponRedemption::sole();
    expect((int) CustomerOrder::sole()->grand_total)->toBe($cart['bill']['grandTotal'])
        ->and($redemption->order_reference)->toBe('app:'.$orderId)
        ->and((int) $redemption->discount_amount)->toBe(5000)
        ->and($this->coupon->fresh()->usage_count)->toBe(1);

    // One per customer: a new cart can't take it again
    couponCart($this);
    ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'FIFTY'])->assertStatus(422);

    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/cancel", ['reasonCode' => 'changed_mind'])->assertOk();
    expect($redemption->fresh()->status)->toBe(RedemptionStatus::Released);
});

test('an online order left unpaid is cancelled after the set time, with its stock and coupon back', function () {
    couponCart($this);
    ($this->api)()->postJson('/api/v1/customer/cart/coupon', ['code' => 'FIFTY'])->assertOk();
    $addressId = couponAddress($this);
    ($this->api)()->postJson('/api/v1/customer/orders', [
        'cartVersion' => ($this->api)()->getJson('/api/v1/customer/cart')->json('data.version'), 'addressId' => $addressId, 'paymentMethod' => 'upi',
    ])->assertCreated();
    $stockAfterOrder = (int) Listing::sole()->stock;

    $this->travel(20)->minutes();
    Artisan::call('payments:expire-unpaid');
    expect(CustomerOrder::sole()->status)->toBe('placed');

    $this->travel(15)->minutes();
    Artisan::call('payments:expire-unpaid');

    $order = CustomerOrder::sole();
    expect($order->status)->toBe('cancelled')
        ->and($order->cancel_reason_code)->toBe('payment_not_completed')
        ->and((int) Listing::sole()->stock)->toBe($stockAfterOrder + 2)
        ->and(CouponRedemption::sole()->status)->toBe(RedemptionStatus::Released);
});

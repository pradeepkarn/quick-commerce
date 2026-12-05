<?php

use App\Models\CustomerAddress;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderTransaction;
use App\Models\Listing;
use App\Models\User;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use App\Services\CustomerApiTokenService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// Online payments for app orders (AppOrderPaymentService): the server opens the Razorpay order, only a valid
// signature or webhook marks an order paid, and cancelling a paid order refunds it through Razorpay.

const APP_RZP_SECRET = 'app_test_secret';
const APP_RZP_WEBHOOK_SECRET = 'app_whsec';

beforeEach(function () {
    config([
        'catalog.declarations_required_from' => null,
        'payments.gateways.razorpay.test.key_id' => 'rzp_test_app',
        'payments.gateways.razorpay.test.key_secret' => APP_RZP_SECRET,
        'payments.gateways.razorpay.webhook_secret' => APP_RZP_WEBHOOK_SECRET,
    ]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentSetting::create(['cod_enabled' => true, 'online_enabled' => true, 'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30]);

    $this->gatewayOrders = 0;
    Http::fake([
        'api.razorpay.com/v1/orders' => function (HttpRequest $request) {
            $this->gatewayOrders++;

            return Http::response(['id' => 'order_APP'.$this->gatewayOrders, 'amount' => $request['amount'], 'currency' => 'INR']);
        },
        'api.razorpay.com/v1/payments/*/refund' => fn (HttpRequest $request) => Http::response([
            'id' => 'rfnd_APP1', 'amount' => $request['amount'], 'status' => 'processed', 'payment_id' => 'pay_APP1',
        ]),
    ]);

    $this->customer = User::factory()->create(['phone' => '9876543210']);
    $this->token = app(CustomerApiTokenService::class)->issue($this->customer, 'Test phone')['plain'];
    $this->product = makeSearchableProduct(['selling_price' => 25000, 'mrp' => 30000]);
    $this->api = fn () => $this->withToken($this->token)->withHeader('X-Store-Id', $this->product->variants()->firstOrFail()->listings()->firstOrFail()->store_id);
});

/** A cart with two of the test product and a saved address; returns [cartVersion, addressId]. */
function appCheckout($test): array
{
    $variantId = $test->product->variants()->first()->id;
    $cart = ($test->api)()->putJson("/api/v1/customer/cart/items/{$variantId}", ['qty' => 2])->assertOk()->json('data');
    $address = ($test->api)()->postJson('/api/v1/customer/addresses', [
        'label' => 'home', 'houseDetails' => '12, Rose Apartments', 'area' => 'Sector 62', 'city' => 'Noida', 'state' => 'Uttar Pradesh',
        'postalCode' => '201301', 'location' => ['lat' => 28.62, 'lng' => 77.36], 'receiverName' => 'Asha', 'receiverPhone' => '9876543210',
    ])->assertCreated()->json('data');

    return [(int) $cart['version'], (string) $address['id']];
}

function placeAppOrder($test, string $method = 'upi')
{
    [$version, $addressId] = appCheckout($test);

    return ($test->api)()->postJson('/api/v1/customer/orders', ['cartVersion' => $version, 'addressId' => $addressId, 'paymentMethod' => $method]);
}

function rzpSignature(string $orderId, string $paymentId): string
{
    return hash_hmac('sha256', $orderId.'|'.$paymentId, APP_RZP_SECRET);
}

test('an online order opens a Razorpay order on the server for the cart total', function () {
    $response = placeAppOrder($this)->assertCreated();

    $order = CustomerOrder::sole();
    expect($response->json('data.razorpay.keyId'))->toBe('rzp_test_app')
        ->and($response->json('data.razorpay.razorpayOrderId'))->toBe('order_APP1')
        ->and($response->json('data.razorpay.amount'))->toBe((int) $order->grand_total)
        ->and($order->payment_status)->toBe('pending')
        ->and($order->status)->toBe('placed')
        ->and(CustomerOrderTransaction::where('type', 'charge')->sole()->gateway_order_id)->toBe('order_APP1');

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/orders')
        && $r['amount'] === (int) $order->grand_total && $r['receipt'] === $order->order_number
        && $r['notes']['customer_order_id'] === (string) $order->id);
});

test('a competing stock change during payment initialization prevents local order placement', function () {
    $listing = Listing::sole();
    Http::fake(['api.razorpay.com/v1/orders' => function (HttpRequest $request) use ($listing) {
        $listing->update(['stock' => 1]);

        return Http::response(['id' => 'order_STOCK_CHANGED', 'amount' => $request['amount'], 'currency' => 'INR']);
    }]);

    placeAppOrder($this)->assertConflict()->assertJsonPath('error.code', 'out_of_stock');
    expect(CustomerOrder::count())->toBe(0)
        ->and(CustomerOrderTransaction::count())->toBe(0)
        ->and($listing->fresh()->stock)->toBe(1);
});

test('a made-up payment is refused: the order stays unpaid', function () {
    $orderId = placeAppOrder($this)->json('data.order.id');

    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/payment/verify", [
        'razorpayOrderId' => 'order_APP1', 'razorpayPaymentId' => 'pay_FAKE', 'razorpaySignature' => 'not-a-real-signature',
    ])->assertStatus(422)->assertJsonPath('error.code', 'payment_not_verified');

    // A valid signature, but for another gateway order, is refused too
    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/payment/verify", [
        'razorpayOrderId' => 'order_OTHER', 'razorpayPaymentId' => 'pay_X', 'razorpaySignature' => rzpSignature('order_OTHER', 'pay_X'),
    ])->assertStatus(422);

    expect(CustomerOrder::sole()->payment_status)->toBe('pending')
        ->and(CustomerOrderTransaction::where('type', 'charge')->sole()->status)->toBe('pending');
});

test('a correctly signed payment marks the order paid and confirmed, once', function () {
    $orderId = placeAppOrder($this)->json('data.order.id');
    $body = ['razorpayOrderId' => 'order_APP1', 'razorpayPaymentId' => 'pay_APP1', 'razorpaySignature' => rzpSignature('order_APP1', 'pay_APP1')];

    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/payment/verify", $body)->assertOk()
        ->assertJsonPath('data.paymentStatus', 'paid');
    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/payment/verify", $body)->assertOk();

    $order = CustomerOrder::sole();
    $charge = CustomerOrderTransaction::where('type', 'charge')->sole();
    expect($order->payment_status)->toBe('paid')
        ->and($order->status)->toBe('accepted')
        ->and(collect($order->timeline)->where('status', 'accepted'))->toHaveCount(1)
        ->and($charge->status)->toBe('captured')
        ->and($charge->gateway_payment_id)->toBe('pay_APP1');
});

test('the webhook confirms a payment when the app closed before reporting back', function () {
    placeAppOrder($this);
    $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
        'id' => 'pay_APP1', 'order_id' => 'order_APP1', 'status' => 'captured', 'amount' => (int) CustomerOrder::sole()->grand_total, 'currency' => 'INR', 'method' => 'upi',
    ]]]]);

    $this->call('POST', '/webhooks/payments/razorpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => 'bad',
    ], $body)->assertStatus(400);
    expect(CustomerOrder::sole()->payment_status)->toBe('pending');

    $this->call('POST', '/webhooks/payments/razorpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, APP_RZP_WEBHOOK_SECRET),
        'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_1',
    ], $body)->assertOk();

    expect(CustomerOrder::sole()->payment_status)->toBe('paid')
        ->and(CustomerOrder::sole()->status)->toBe('accepted');
});

test('cancelling a paid order refunds it in full through Razorpay', function () {
    $orderId = placeAppOrder($this)->json('data.order.id');
    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/payment/verify", [
        'razorpayOrderId' => 'order_APP1', 'razorpayPaymentId' => 'pay_APP1', 'razorpaySignature' => rzpSignature('order_APP1', 'pay_APP1'),
    ])->assertOk();

    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/cancel", ['reasonCode' => 'changed_mind'])->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.paymentStatus', 'refunded');

    $order = CustomerOrder::sole();
    $refund = CustomerOrderTransaction::where('type', 'refund')->sole();
    expect($refund->status)->toBe('processed')
        ->and((int) $refund->amount)->toBe((int) $order->grand_total)
        ->and($refund->gateway_refund_id)->toBe('rfnd_APP1');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/payments/pay_APP1/refund') && $r['amount'] === (int) $order->grand_total);
});

test('cancelling an unpaid order calls no refund', function () {
    $orderId = placeAppOrder($this)->json('data.order.id');

    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/cancel", ['reasonCode' => 'changed_mind'])->assertOk();

    expect(CustomerOrderTransaction::where('type', 'refund')->exists())->toBeFalse();
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/refund'));
});

test('retrying a payment reuses the open Razorpay order', function () {
    $orderId = placeAppOrder($this)->json('data.order.id');

    ($this->api)()->postJson("/api/v1/customer/orders/{$orderId}/payment/retry")->assertOk()
        ->assertJsonPath('data.razorpay.razorpayOrderId', 'order_APP1');

    expect($this->gatewayOrders)->toBe(1);
});

test('with online payment switched off, no order is placed and cash on delivery still works', function () {
    PaymentSetting::query()->update(['online_enabled' => false]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);

    placeAppOrder($this)->assertStatus(503)->assertJsonPath('error.code', 'payment_unavailable');
    expect(CustomerOrder::count())->toBe(0);

    [$version, $addressId] = [(int) ($this->api)()->getJson('/api/v1/customer/cart')->json('data.version'), (string) CustomerAddress::sole()->id];
    ($this->api)()->postJson('/api/v1/customer/orders', ['cartVersion' => $version, 'addressId' => $addressId, 'paymentMethod' => 'cod'])
        ->assertCreated()->assertJsonPath('data.razorpay', null);

    expect(CustomerOrder::sole()->payment_method)->toBe('cod')
        ->and($this->gatewayOrders)->toBe(0);
});

test('cash on delivery over the admin\'s COD limit is refused and no order is placed', function () {
    PaymentSetting::query()->update(['cod_max_order_paise' => 10000]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);

    placeAppOrder($this, 'cod')->assertStatus(422)
        ->assertJsonPath('error.fields.paymentMethod.0', 'Cash on Delivery is available on orders up to ₹100.');
    expect(CustomerOrder::count())->toBe(0);
});

test('cash on delivery is refused when the admin has switched it off', function () {
    PaymentSetting::query()->update(['cod_enabled' => false]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);

    placeAppOrder($this, 'cod')->assertStatus(422)
        ->assertJsonPath('error.fields.paymentMethod.0', 'Cash on Delivery is not available right now. Please choose another payment method.');
    expect(CustomerOrder::count())->toBe(0);
});

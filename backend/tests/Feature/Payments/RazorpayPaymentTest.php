<?php

use App\Alerts\Mail\OrderAlertMail;
use App\Alerts\Models\OrderAlertSetting;
use App\Alerts\OrderAlerts;
use App\Checkout\Models\CheckoutIntent;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Fees\Models\FeeCollectionRule;
use App\Fees\Models\FeeSchedule;
use App\Mail\CustomerOrderConfirmationMail;
use App\Mail\RefundStatusMail;
use App\Mail\SellerNewOrderMail;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Cart;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\Contracts\SellerOrderShippingDetailsLookupInterface;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\RefundStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Payments\DTOs\GatewayPaymentDto;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use App\Payments\Models\PaymentReconciliation;
use App\Payments\Models\PaymentSetting;
use App\Payments\Models\PaymentWebhook;
use App\Payments\Services\CancellationFeeCalculator;
use App\Payments\Services\HeldPaymentCapture;
use App\Payments\Services\OnlinePaymentService;
use App\Payments\Services\PaymentReconciliationService;
use App\Payments\Services\PaymentSettingsService;
use App\Services\CartService;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

const RZP_SECRET = 'test_secret_abc';
const RZP_WEBHOOK_SECRET = 'whsec_test_xyz';

beforeEach(function () {
    config([
        'payments.gateways.razorpay.test.key_id' => 'rzp_test_key',
        'payments.gateways.razorpay.test.key_secret' => RZP_SECRET,
        'payments.gateways.razorpay.webhook_secret' => RZP_WEBHOOK_SECRET,
    ]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentSetting::create(['cod_enabled' => true, 'online_enabled' => true, 'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    Mail::fake();
});

/**
 * One Razorpay fake per test (a second Http::fake does not replace the first).
 *
 * @param  array<string, mixed>  $payment  the payment entity Razorpay returns
 * @param  list<array<string, mixed>>  $orderPayments
 */
function fakeRazorpay(array $payment = [], array $orderPayments = [], string $refundStatus = 'processed', int $refundHttpStatus = 200, string $fetchedRefundStatus = 'processed', array $listed = [], array $fetchedRefund = []): void
{
    Http::fake([
        'api.razorpay.com/v1/payments?*' => Http::response(['items' => $listed]),
        'api.razorpay.com/v1/orders/*/payments' => Http::response(['items' => $orderPayments]),
        'api.razorpay.com/v1/orders' => fn (HttpRequest $request) => Http::response(['id' => 'order_RZP1', 'amount' => $request['amount'], 'currency' => 'INR']),
        'api.razorpay.com/v1/payments/*/capture' => Http::response(array_merge($payment, ['status' => 'captured'])),
        'api.razorpay.com/v1/payments/*/refund' => fn (HttpRequest $request) => $refundHttpStatus === 200
            ? Http::response(['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => $request['amount'], 'status' => $refundStatus])
            : Http::response(['error' => ['description' => 'The amount is more than what can be refunded']], $refundHttpStatus),
        'api.razorpay.com/v1/refunds/*' => Http::response(array_merge(['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => 149900, 'status' => $fetchedRefundStatus], $fetchedRefund)),
        'api.razorpay.com/v1/payments/*' => Http::response($payment),
    ]);
}

/**
 * A paid online order and its package, cancelled by the customer (which creates the refund).
 *
 * @return array{order: Order, sellerOrder: SellerOrder, ctx: array<string, mixed>}
 */
function cancelPaidOnlineOrder($test): array
{
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);
    startPayment($order);
    postRazorpayWebhook($test, capturedEvent(rzpPayment()))->assertOk();

    $sellerOrder = $order->sellerOrders()->sole();
    app(OrderService::class)->cancelSellerOrder($sellerOrder->fresh(), 'customer', $ctx['customer']->id, 'Changed my mind');

    return ['order' => $order, 'sellerOrder' => $sellerOrder, 'ctx' => $ctx];
}

function refundEvent(string $event, string $status): array
{
    return ['event' => $event, 'payload' => ['refund' => ['entity' => ['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => 149900, 'status' => $status]]]];
}

function rzpPayment(string $status = 'captured', int $amount = 149900, string $id = 'pay_1'): array
{
    return ['id' => $id, 'order_id' => 'order_RZP1', 'status' => $status, 'amount' => $amount, 'currency' => 'INR', 'method' => 'upi'];
}

/**
 * @return array{listing: Listing, customer: User, address: CustomerAddress, seller: SellerProfile}
 */
function rzpCatalog(): array
{
    $brand = Brand::create(['name' => 'RzpToys', 'slug' => 'rzptoys-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Puzzles', 'slug' => 'puzzles-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 18.0]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'pickup_state' => 'Karnataka']);
    $product = Product::create(['vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Jigsaw', 'slug' => 'jigsaw-'.uniqid(), 'description' => 'Puzzle', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.uniqid(), 'mrp' => 200000, 'selling_price' => 149900, 'stock' => 10, 'status' => ListingStatus::Active]);

    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Ravi K', 'phone' => '9876543210', 'pincode' => '560001', 'locality' => 'MG Road',
        'address_line' => 'Flat 2', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'type' => 'home', 'is_default' => true,
    ]);

    return compact('listing', 'customer', 'address', 'seller');
}

function placeOnlineOrder(array $ctx): Order
{
    return app(OrderService::class)->place(new PlaceOrderData(
        userId: $ctx['customer']->id,
        addressId: $ctx['address']->id,
        paymentMethod: 'online',
        lines: [['listing_id' => $ctx['listing']->id, 'qty' => 1]],
        expectedTotal: 149900,
        idempotencyKey: (string) Str::ulid(),
    ));
}

function startPayment(Order $order): Payment
{
    app(OnlinePaymentService::class)->start($order);

    return Payment::where('order_id', $order->id)->sole();
}

function rzpSignature(string $orderId, string $paymentId): string
{
    return hash_hmac('sha256', $orderId.'|'.$paymentId, RZP_SECRET);
}

function postRazorpayWebhook($test, array $payload, ?string $secret = RZP_WEBHOOK_SECRET, string $eventId = 'evt_1')
{
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/payments/razorpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, (string) $secret),
        'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
    ], $body);
}

function capturedEvent(array $payment): array
{
    return ['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => $payment]]];
}

test('an online order waits for payment: stock held, hidden from the seller, no mails yet', function () {
    fakeRazorpay();
    $ctx = rzpCatalog();

    $order = placeOnlineOrder($ctx);

    expect($order->status)->toBe(OrderStatus::PendingPayment)
        ->and($order->payment_method)->toBe(PaymentMethod::Online)
        ->and($ctx['listing']->fresh()->stock)->toBe(9);
    expect($order->sellerOrders()->sole()->status)->toBe(SellerOrderStatus::PendingPayment);
    expect(SellerOrder::where('seller_profile_id', $ctx['seller']->id)->visibleToSeller()->count())->toBe(0);
    Mail::assertNothingQueued();
});

test('starting a payment creates the Razorpay order and gives the browser only public options', function () {
    fakeRazorpay();
    $order = placeOnlineOrder(rzpCatalog());

    $checkout = app(OnlinePaymentService::class)->start($order);

    expect($checkout['script'])->toBe('https://checkout.razorpay.com/v1/checkout.js')
        ->and($checkout['options']['key'])->toBe('rzp_test_key')
        ->and($checkout['options']['order_id'])->toBe('order_RZP1')
        ->and($checkout['options']['amount'])->toBe(149900)
        ->and(json_encode($checkout['options']))->not->toContain(RZP_SECRET);

    $payment = Payment::where('order_id', $order->id)->sole();
    expect($payment->status)->toBe(PaymentAttemptStatus::Created)->and($payment->amount_paise)->toBe(149900);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/orders') && $r['amount'] === 149900 && $r['receipt'] === $order->order_number);

    // A retry reuses the same Razorpay order
    app(OnlinePaymentService::class)->start($order);
    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

test('a verified return confirms the order, sends the mails and clears the cart', function () {
    fakeRazorpay(rzpPayment());
    $ctx = rzpCatalog();
    $this->actingAs($ctx['customer']);
    app(CartService::class)->add($ctx['listing']->id, 1);
    $cart = Cart::where('user_id', $ctx['customer']->id)->sole();
    expect($cart->items()->count())->toBe(1);

    $order = placeOnlineOrder($ctx);
    startPayment($order);

    $this->post(route('payments.return', ['order' => $order->order_number]), [
        'razorpay_payment_id' => 'pay_1',
        'razorpay_order_id' => 'order_RZP1',
        'razorpay_signature' => rzpSignature('order_RZP1', 'pay_1'),
    ])->assertRedirect(route('orders.success', ['order' => $order->order_number]));

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Placed)
        ->and($order->payment_status)->toBe(PaymentStatus::Completed)
        ->and($order->sellerOrders()->sole()->status)->toBe(SellerOrderStatus::Placed);
    expect(Payment::where('order_id', $order->id)->sole())
        ->status->toBe(PaymentAttemptStatus::Captured)
        ->gateway_payment_id->toBe('pay_1')
        ->method_detail->toBe('upi');
    expect(SellerOrder::where('seller_profile_id', $ctx['seller']->id)->visibleToSeller()->count())->toBe(1);
    Mail::assertQueued(CustomerOrderConfirmationMail::class);
    Mail::assertQueued(SellerNewOrderMail::class);
    expect($cart->items()->count())->toBe(0);
});

test('a return with a wrong signature does not confirm the order', function () {
    fakeRazorpay(rzpPayment());
    $ctx = rzpCatalog();
    $this->actingAs($ctx['customer']);
    $order = placeOnlineOrder($ctx);
    startPayment($order);

    $this->post(route('payments.return', ['order' => $order->order_number]), [
        'razorpay_payment_id' => 'pay_1',
        'razorpay_order_id' => 'order_RZP1',
        'razorpay_signature' => 'forged',
    ])->assertRedirect(route('orders.pay', ['order' => $order->order_number]))
        ->assertSessionHas('payment_error');

    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
    Mail::assertNothingQueued();
});

test('another customer cannot post a return for the order', function () {
    fakeRazorpay(rzpPayment());
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);

    $this->actingAs(User::factory()->create())
        ->post(route('payments.return', ['order' => $order->order_number]), ['razorpay_order_id' => 'order_RZP1'])
        ->assertForbidden();
});

test('a signed webhook confirms the order once, even if it arrives twice', function () {
    fakeRazorpay(rzpPayment());
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);

    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();
    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Placed);
    expect(PaymentWebhook::count())->toBe(1)
        ->and(PaymentWebhook::sole()->processed_at)->not->toBeNull();
    Mail::assertQueued(CustomerOrderConfirmationMail::class, 1);
});

test('a webhook with a bad signature is rejected', function () {
    fakeRazorpay(rzpPayment());
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);

    postRazorpayWebhook($this, capturedEvent(rzpPayment()), 'wrong-secret')->assertStatus(400);

    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
        ->and(PaymentWebhook::count())->toBe(0);
});

test('an authorised payment is captured before the order is confirmed', function () {
    fakeRazorpay(rzpPayment('authorized'));
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);

    postRazorpayWebhook($this, ['event' => 'payment.authorized', 'payload' => ['payment' => ['entity' => rzpPayment('authorized')]]])->assertOk();

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_1/capture') && $r['amount'] === 149900);
    expect($order->fresh()->status)->toBe(OrderStatus::Placed);
});

test('a failed payment is recorded and the order stays open for a retry', function () {
    fakeRazorpay();
    $order = placeOnlineOrder(rzpCatalog());
    $payment = startPayment($order);

    postRazorpayWebhook($this, ['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => rzpPayment('failed') + ['error_description' => 'Payment declined by bank']]]])->assertOk();

    expect($payment->fresh())->status->toBe(PaymentAttemptStatus::Failed)->failure_reason->toBe('Payment declined by bank');
    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
});

test('a capture for a different amount is flagged and does not confirm the order', function () {
    fakeRazorpay(rzpPayment('captured', 100));
    $order = placeOnlineOrder(rzpCatalog());
    $payment = startPayment($order);

    postRazorpayWebhook($this, capturedEvent(rzpPayment('captured', 100)))->assertOk();

    expect($payment->fresh()->flag)->toBe(OnlinePaymentService::FLAG_AMOUNT_MISMATCH);
    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
});

test('unpaid orders are cancelled after the deadline: stock back, sellers never told', function () {
    fakeRazorpay([], []);
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);
    $payment = startPayment($order);

    $this->travel(29)->minutes();
    Artisan::call('payments:expire-unpaid');
    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);

    $this->travel(2)->minutes();
    Artisan::call('payments:expire-unpaid');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->payment_status)->toBe(PaymentStatus::Cancelled)
        ->and($order->sellerOrders()->sole()->status)->toBe(SellerOrderStatus::Cancelled)
        ->and($ctx['listing']->fresh()->stock)->toBe(10)
        ->and($payment->fresh()->status)->toBe(PaymentAttemptStatus::Expired);
    Mail::assertNothingQueued();
});

test('before cancelling, a payment whose webhook was missed is found and the order confirmed', function () {
    fakeRazorpay(rzpPayment(), [rzpPayment()]);
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);

    $this->travel(31)->minutes();
    Artisan::call('payments:expire-unpaid');

    expect($order->fresh()->status)->toBe(OrderStatus::Placed);
});

test('money captured after the order was cancelled is refunded in full and flagged', function () {
    fakeRazorpay(rzpPayment(), []);
    $order = placeOnlineOrder(rzpCatalog());
    $payment = startPayment($order);

    $this->travel(31)->minutes();
    Artisan::call('payments:expire-unpaid');
    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);

    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_1/refund') && $r['amount'] === 149900);
    expect($payment->fresh())->flag->toBe(OnlinePaymentService::FLAG_LATE_CAPTURE)->gateway_refund_id->toBe('rfnd_1');
    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);
});

test('a paid online package ships as prepaid and counts as charged', function () {
    fakeRazorpay(rzpPayment());
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();

    $sellerOrder = $order->sellerOrders()->sole();
    expect(app(SellerOrderShippingDetailsLookupInterface::class)->getShippingDetails($sellerOrder->id)->isCod)->toBeFalse();
    expect(app(CustomerRefundServiceInterface::class)->customerChargedForUndeliveredUnits($sellerOrder->id))->toBeTrue();
});

test('checkout offers Pay online and sends the customer to the pay page', function () {
    fakeRazorpay();
    $ctx = rzpCatalog();
    $intent = CheckoutIntent::create([
        'id' => (string) Str::ulid(),
        'user_id' => $ctx['customer']->id,
        'source' => 'cart',
        'lines' => [['listing_id' => $ctx['listing']->id, 'qty' => 1]],
        'status' => 'pending',
        'expires_at' => now()->addMinutes(30),
    ]);
    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $intent->id])
        ->set('selectedAddressId', $ctx['address']->id)
        ->assertSee('Pay online')
        ->set('paymentMethod', 'online')
        ->assertSee('CONTINUE TO PAYMENT')
        ->call('confirmOrder')
        ->assertRedirectContains('/pay');

    $order = Order::where('checkout_intent_id', $intent->id)->sole();
    expect($order->status)->toBe(OrderStatus::PendingPayment);
});

test('the pay page opens checkout, and sends a paid order to the success page', function () {
    fakeRazorpay(rzpPayment());
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);
    $this->actingAs($ctx['customer']);

    $this->get(route('orders.success', ['order' => $order->order_number]))->assertRedirect(route('orders.pay', ['order' => $order->order_number]));

    Livewire::test('pages::storefront.order-pay', ['order' => $order->order_number])
        ->assertSee('Complete your payment')
        ->assertSee('₹1,499')
        ->call('startPayment')
        ->assertDispatched('payment-checkout');

    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();

    Livewire::test('pages::storefront.order-pay', ['order' => $order->order_number])
        ->assertRedirect(route('orders.success', ['order' => $order->order_number]));
});

test('the order page asks the customer to pay while payment is pending', function () {
    fakeRazorpay();
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);

    $this->actingAs($ctx['customer'])
        ->get(route('orders.show', ['order' => $order->order_number]))
        ->assertOk()
        ->assertSee('Payment not completed')
        ->assertSee(route('orders.pay', ['order' => $order->order_number]));
});

test('admin settings show the Razorpay keys and the webhook URL', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Payments P2 '.uniqid(), 'admin');
    $role->givePermissionTo(AdminPermissions::PAYMENTS_MANAGE);
    $admin->assignRole($role);

    Livewire::actingAs($admin->fresh(), 'admin')
        ->test('pages::admin.payment-settings')
        ->assertSee('Razorpay')
        ->assertSee(route('payments.webhook', ['gateway' => 'razorpay']));
});

test('online cannot be switched on without the webhook secret', function () {
    config(['payments.gateways.razorpay.webhook_secret' => null]);
    $admin = Admin::factory()->create(['is_active' => true]);

    expect(fn () => app(PaymentSettingsService::class)->update([
        'cod_enabled' => true, 'cod_max_order_rupees' => null, 'online_enabled' => true,
        'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30,
    ], $admin))->toThrow(ValidationException::class);
});

test('the fee screen sets a collection fee per payment method, and old cod rules still apply', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $admin->givePermissionTo(AdminPermissions::FEES_MANAGE);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.fees-edit');
    expect(array_column($page->get('collectionRules'), 'payment_method'))->toBe(['cash_on_delivery', 'online']);

    $page->set('name', 'Gateway fee schedule')
        ->set('collectionRules.1.rate_percent', '2')
        ->call('save')
        ->assertHasNoErrors();

    $schedule = FeeSchedule::where('name', 'Gateway fee schedule')->sole();
    expect(FeeCollectionRule::where('fee_schedule_id', $schedule->id)->where('payment_method', 'online')->sole()->rate_bps)->toBe(200);

    // A schedule saved before this change used "cod"; editing it shows the fee under Cash on Delivery
    FeeCollectionRule::where('fee_schedule_id', $schedule->id)->where('payment_method', 'cash_on_delivery')->update(['payment_method' => 'cod', 'rate_bps' => 150]);
    $edit = Livewire::actingAs($admin, 'admin')->test('pages::admin.fees-edit', ['feeSchedule' => $schedule->id]);
    expect($edit->get('collectionRules.0'))->toMatchArray(['payment_method' => 'cash_on_delivery', 'rate_percent' => '1.5']);
});

test('cancelling a paid online package before it ships creates a refund for the customer', function () {
    fakeRazorpay(rzpPayment());
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);
    startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();

    $sellerOrder = $order->sellerOrders()->sole();
    app(OrderService::class)->cancelSellerOrder($sellerOrder->fresh(), 'customer', $ctx['customer']->id, 'Changed my mind');

    $refund = CustomerRefund::where('source_type', OrderService::CANCELLATION_REFUND_SOURCE)->sole();
    expect($refund->seller_order_id)->toBe($sellerOrder->id)
        ->and((int) $refund->amount_paise)->toBe(149900);
});

test('cancelling a COD package creates no refund', function () {
    $ctx = rzpCatalog();
    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $ctx['customer']->id, addressId: $ctx['address']->id, paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $ctx['listing']->id, 'qty' => 1]], expectedTotal: 149900, idempotencyKey: (string) Str::ulid(),
    ));

    app(OrderService::class)->cancelSellerOrder($order->sellerOrders()->sole(), 'customer', $ctx['customer']->id, 'Changed my mind');

    expect(CustomerRefund::count())->toBe(0);
});

test('a refund on a paid online order goes back to the original payment method through Razorpay', function () {
    fakeRazorpay(rzpPayment());
    cancelPaidOnlineOrder($this);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_1/refund') && $r['amount'] === 149900 && str_starts_with((string) $r['receipt'], 'refund-'));

    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Paid)
        ->and($refund->payout_method)->toBe(CustomerRefund::METHOD_ORIGINAL)
        ->and($refund->gateway)->toBe('razorpay')
        ->and($refund->gateway_refund_id)->toBe('rfnd_1')
        ->and($refund->paid_at)->not->toBeNull();
    Mail::assertQueued(RefundStatusMail::class);
});

test('a refund Razorpay is still processing completes on the refund.processed webhook', function () {
    fakeRazorpay(rzpPayment(), [], 'pending');
    ['ctx' => $ctx] = cancelPaidOnlineOrder($this);

    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Processing);
    expect(app(CustomerRefundServiceInterface::class)->hasOpenRefunds($ctx['customer']->id))->toBeTrue();

    postRazorpayWebhook($this, refundEvent('refund.processed', 'processed'), RZP_WEBHOOK_SECRET, 'evt_refund_1')->assertOk();

    expect($refund->fresh()->status)->toBe(RefundStatus::Paid);
    Mail::assertQueued(RefundStatusMail::class, fn (RefundStatusMail $mail) => $mail->hasTo($ctx['customer']->email));
});

test('a refund Razorpay fails asks the customer for UPI or bank details, then admin pays by hand', function () {
    fakeRazorpay(rzpPayment(), [], 'pending');
    ['ctx' => $ctx] = cancelPaidOnlineOrder($this);

    postRazorpayWebhook($this, refundEvent('refund.failed', 'failed'), RZP_WEBHOOK_SECRET, 'evt_refund_2')->assertOk();

    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Failed)
        ->and($refund->failure_reason)->toContain('Add your UPI ID or bank details');

    $refunds = app(CustomerRefundServiceInterface::class);
    $refunds->updatePayoutDetails($refund->id, $ctx['customer']->id, ['payout_method' => 'upi', 'upi_id' => 'ravi@okbank']);
    expect($refund->fresh()->status)->toBe(RefundStatus::Pending);

    $refunds->markPaid($refund->id, 'UTR123456', Admin::factory()->create()->id);
    expect($refund->fresh())->status->toBe(RefundStatus::Paid)->utr->toBe('UTR123456');
});

test('when Razorpay refuses the refund it waits for a manual payout', function () {
    fakeRazorpay(rzpPayment(), [], 'processed', 400);
    cancelPaidOnlineOrder($this);

    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Pending)
        ->and($refund->gateway_refund_id)->toBeNull()
        ->and($refund->hasPayoutDetails())->toBeFalse();
});

test('refunds whose webhook was missed are completed by the hourly sync', function () {
    fakeRazorpay(rzpPayment(), [], 'pending', 200, 'processed');
    cancelPaidOnlineOrder($this);
    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Processing);

    Artisan::call('payments:sync-refunds');
    expect($refund->fresh()->status)->toBe(RefundStatus::Processing); // too recent to ask yet

    $this->travel(20)->minutes();
    Artisan::call('payments:sync-refunds');

    expect($refund->fresh()->status)->toBe(RefundStatus::Paid);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/refunds/rfnd_1'));
});

test('the order page tells the customer the refund is going back to how they paid', function () {
    fakeRazorpay(rzpPayment(), [], 'pending');
    ['order' => $order, 'ctx' => $ctx] = cancelPaidOnlineOrder($this);

    $this->actingAs($ctx['customer'])
        ->get(route('orders.show', ['order' => $order->order_number]))
        ->assertOk()
        ->assertSee('Refund in Progress')
        ->assertSee('Being refunded to the card, UPI or account you paid with')
        ->assertDontSee('Add UPI or bank details to receive your refund');
});

test('a refund webhook for a refund we did not make is ignored', function () {
    fakeRazorpay();

    postRazorpayWebhook($this, refundEvent('refund.processed', 'processed'), RZP_WEBHOOK_SECRET, 'evt_refund_x')->assertOk();

    expect(PaymentWebhook::sole()->processed_at)->not->toBeNull();
});

function paymentsStaff(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Payments P4 '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

test('the payments list needs payments.view and shows attempts with their flags', function () {
    fakeRazorpay(rzpPayment('captured', 100));
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment('captured', 100)))->assertOk(); // amount mismatch: flagged

    $this->actingAs(paymentsStaff([AdminPermissions::ORDERS_VIEW]), 'admin')->get(route('admin.payments.index'))->assertForbidden();

    Livewire::actingAs(paymentsStaff([AdminPermissions::PAYMENTS_VIEW]), 'admin')
        ->test('pages::admin.payments-index')
        ->assertSee($order->order_number)
        ->assertSee('Amount does not match the order')
        ->assertSee('1 payment(s) need a look')
        ->assertDontSee('Mark resolved')
        ->set('status', 'flagged')
        ->assertSee($order->order_number)
        ->set('status', 'failed')
        ->assertDontSee($order->order_number);
});

test('Check with Razorpay applies a payment whose webhook was missed', function () {
    fakeRazorpay(rzpPayment(), [rzpPayment()]);
    $order = placeOnlineOrder(rzpCatalog());
    $payment = startPayment($order);

    Livewire::actingAs(paymentsStaff([AdminPermissions::PAYMENTS_VIEW]), 'admin')
        ->test('pages::admin.payments-index')
        ->call('recheck', $payment->id)
        ->assertForbidden();

    Livewire::actingAs(paymentsStaff([AdminPermissions::PAYMENTS_VIEW, AdminPermissions::PAYMENTS_MANAGE]), 'admin')
        ->test('pages::admin.payments-index')
        ->call('recheck', $payment->id)
        ->assertSee('Checked with the gateway: Paid.');

    expect($order->fresh()->status)->toBe(OrderStatus::Placed);
});

test('a flagged payment can be marked resolved and leaves the needs-a-look count', function () {
    fakeRazorpay(rzpPayment('captured', 100));
    $order = placeOnlineOrder(rzpCatalog());
    $payment = startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment('captured', 100)))->assertOk();

    Livewire::actingAs(paymentsStaff([AdminPermissions::PAYMENTS_VIEW, AdminPermissions::PAYMENTS_MANAGE]), 'admin')
        ->test('pages::admin.payments-index')
        ->call('resolveFlag', $payment->id)
        ->assertSee('0 payment(s) need a look');

    expect($payment->fresh()->flag_resolved_at)->not->toBeNull();
});

test('the daily check matches, syncs, reports unknown payments and flags ones the gateway lacks', function () {
    $ctx = rzpCatalog();

    // A: paid and recorded here; listed by Razorpay -> matched
    fakeRazorpay(rzpPayment(), [], 'processed', 200, 'processed', [
        rzpPayment('captured', 149900, 'pay_1'),
        ['id' => 'pay_other', 'order_id' => 'order_OTHER', 'status' => 'captured', 'amount' => 5000, 'currency' => 'INR'],
        ['id' => 'pay_failed', 'order_id' => 'order_X', 'status' => 'failed', 'amount' => 5000, 'currency' => 'INR'],
    ]);
    $a = placeOnlineOrder($ctx);
    startPayment($a);
    postRazorpayWebhook($this, capturedEvent(rzpPayment()), RZP_WEBHOOK_SECRET, 'evt_a')->assertOk();

    // B: recorded as paid here but missing from the gateway's list -> flagged
    $b = placeOnlineOrder($ctx);
    Payment::create([
        'order_id' => $b->id, 'gateway' => 'razorpay', 'mode' => 'test', 'gateway_order_id' => 'order_B', 'gateway_payment_id' => 'pay_B',
        'amount_paise' => 149900, 'status' => PaymentAttemptStatus::Captured, 'captured_at' => now(),
    ]);

    $result = app(PaymentReconciliationService::class)->reconcile(now());

    expect($result->gateway_captured)->toBe(2)
        ->and($result->matched)->toBe(1)
        ->and(array_column($result->issues, 'type'))->toEqualCanonicalizing(['unknown_at_gateway', 'not_at_gateway']);
    expect(Payment::where('gateway_payment_id', 'pay_B')->sole()->flag)->toBe('not_at_gateway');

    // Running the same day again updates the same record
    app(PaymentReconciliationService::class)->reconcile(now());
    expect(PaymentReconciliation::count())->toBe(1);
});

test('the daily check applies a capture that was never recorded here', function () {
    fakeRazorpay(rzpPayment(), [], 'processed', 200, 'processed', [rzpPayment()]);
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);

    $result = app(PaymentReconciliationService::class)->reconcile(now());

    expect(array_column($result->issues, 'type'))->toBe(['synced']);
    expect($order->fresh()->status)->toBe(OrderStatus::Placed);
});

test('the reconcile command checks yesterday by default and skips without keys', function () {
    fakeRazorpay();
    Artisan::call('payments:reconcile');
    expect(PaymentReconciliation::sole()->for_date->toDateString())
        ->toBe(now(config('app.display_timezone', 'Asia/Kolkata'))->subDay()->toDateString());

    config(['payments.gateways.razorpay.test.key_secret' => null]);
    expect(Artisan::call('payments:reconcile', ['--date' => '2026-11-01']))->toBe(0);
    expect(PaymentReconciliation::count())->toBe(1);
});

test('the admin order page shows how the order was paid', function () {
    fakeRazorpay(rzpPayment());
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();

    $this->actingAs(paymentsStaff([AdminPermissions::ORDERS_VIEW, AdminPermissions::PAYMENTS_VIEW]), 'admin')
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertSee('Online payment · Completed')
        ->assertSee('pay_1')
        ->assertSee('Open in Payments');
});

test('a paid online order says so on the customer, seller and admin pages and in the emails', function () {
    fakeRazorpay(rzpPayment());
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);
    startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();
    $sellerOrder = $order->sellerOrders()->sole();

    $this->actingAs($ctx['customer'])
        ->get(route('orders.show', ['order' => $order->order_number]))
        ->assertOk()
        ->assertSee('Online payment')
        ->assertSee('Paid')
        ->assertDontSee('Cash on Delivery')
        ->assertSee('Awaiting payment')   // activity log label, not "Pending_payment"
        ->assertDontSee('Pending_payment');

    $this->actingAs($ctx['seller']->user)
        ->get(route('seller.orders.show', ['sellerOrder' => $sellerOrder->id]))
        ->assertOk()
        ->assertSee('Paid online: prepaid, nothing to collect');

    Mail::assertQueued(CustomerOrderConfirmationMail::class, fn ($mail) => str_contains($mail->render(), 'Payment method: Online payment (paid)'));
    Mail::assertQueued(SellerNewOrderMail::class, fn ($mail) => str_contains($mail->render(), 'Paid online: prepaid, nothing to collect'));
});

test('a COD order tells the seller how much the courier collects', function () {
    $ctx = rzpCatalog();
    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $ctx['customer']->id, addressId: $ctx['address']->id, paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $ctx['listing']->id, 'qty' => 1]], expectedTotal: 149900, idempotencyKey: (string) Str::ulid(),
    ));

    $this->actingAs($ctx['customer'])
        ->get(route('orders.show', ['order' => $order->order_number]))
        ->assertSee('Cash on Delivery')
        ->assertDontSee('Online payment');

    $this->actingAs($ctx['seller']->user)
        ->get(route('seller.orders.show', ['sellerOrder' => $order->sellerOrders()->sole()->id]))
        ->assertSee('Cash on Delivery: the courier collects ₹1,499 from the customer');

    Mail::assertQueued(CustomerOrderConfirmationMail::class, fn ($mail) => str_contains($mail->render(), 'Payment method: Cash on Delivery'));
});

test('the admin order page shows the product image and nothing to collect for a paid online order', function () {
    fakeRazorpay(rzpPayment());
    $order = placeOnlineOrder(rzpCatalog());
    startPayment($order);
    postRazorpayWebhook($this, capturedEvent(rzpPayment()))->assertOk();
    $order->sellerOrders()->sole()->items()->update(['image_path' => 'https://staging.khilauna.com/storage/products/lamp-320.webp']);

    $this->actingAs(paymentsStaff([AdminPermissions::ORDERS_VIEW]), 'admin')
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertSee('src="https://staging.khilauna.com/storage/products/lamp-320.webp"', false)
        ->assertDontSee('/storage/https://', false)
        ->assertSee('₹0 · Paid online')
        ->assertDontSee('COD to Collect')
        ->assertSee('Awaiting payment → Placed');
});

test('order item images work for full addresses and for older stored paths', function () {
    $item = new OrderItem;

    $item->image_path = 'https://cdn.example.com/a.webp';
    expect($item->imageUrl())->toBe('https://cdn.example.com/a.webp');

    $item->image_path = 'products/a.jpg';
    expect($item->imageUrl())->toEndWith('/storage/products/a.jpg');

    $item->image_path = null;
    expect($item->imageUrl())->toBeNull();
});

// docs/prompts/order-alerts.md, R1: refunds made in the Razorpay dashboard

/** A paid online order whose automatic refund Razorpay refused (no balance), with the customer's UPI given. */
function refusedRefund($test, array $fetchedRefund = []): array
{
    fakeRazorpay(rzpPayment(), [], 'processed', 400, 'processed', [], $fetchedRefund);
    $result = cancelPaidOnlineOrder($test);
    $refund = CustomerRefund::sole();
    app(CustomerRefundServiceInterface::class)->updatePayoutDetails($refund->id, $result['ctx']['customer']->id, ['payout_method' => 'upi', 'upi_id' => 'ravi@okbank']);

    return $result + ['refund' => $refund->fresh()];
}

test('admin records a refund made in the Razorpay dashboard: checked with Razorpay, refunded, customer emailed', function () {
    ['order' => $order, 'refund' => $refund, 'ctx' => $ctx] = refusedRefund($this, ['id' => 'rfnd_Dash123']);
    expect($refund->status)->toBe(RefundStatus::Pending)->and($order->fresh()->paymentLabel())->toBe('Completed');

    Livewire::actingAs(paymentsStaff([AdminPermissions::RETURNS_VIEW, AdminPermissions::REFUNDS_MANAGE]), 'admin')
        ->test('pages::admin.refunds-index')
        ->assertSeeHtml('data-test="record-gateway-refund"')
        ->set("gatewayRefundId.{$refund->id}", 'rfnd_Dash123')
        ->call('recordGatewayRefund', $refund->id);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/refunds/rfnd_Dash123'));
    expect($refund->fresh())
        ->status->toBe(RefundStatus::Paid)
        ->payout_method->toBe(CustomerRefund::METHOD_ORIGINAL)
        ->gateway_refund_id->toBe('rfnd_Dash123')
        ->upi_id->toBeNull()
        ->and($order->fresh()->paymentLabel())->toBe('Refunded');
    Mail::assertQueued(RefundStatusMail::class);

    $this->actingAs($ctx['customer'])->get(route('orders.show', ['order' => $order->order_number]))
        ->assertOk()->assertSeeHtml('data-test="order-payment-label">Refunded');
});

test('a Razorpay refund for another amount, another payment, or a failed one is refused', function (array $fetched, string $message) {
    ['refund' => $refund] = refusedRefund($this, $fetched);

    expect(fn () => app(CustomerRefundServiceInterface::class)->recordGatewayRefund($refund->id, 'rfnd_Other123', Admin::factory()->create()->id))
        ->toThrow(DomainException::class, $message);
    expect($refund->fresh()->status)->toBe(RefundStatus::Pending);
})->with([
    'another amount' => [['amount' => 50000], 'Record it only when the amounts match'],
    'another payment' => [['payment_id' => 'pay_other'], 'is for a different payment'],
    'failed' => [['status' => 'failed'], 'Razorpay says that refund failed'],
]);

test('the refund ID must look like a Razorpay refund ID, and a COD refund has none to record', function () {
    ['refund' => $refund] = refusedRefund($this);
    $refunds = app(CustomerRefundServiceInterface::class);

    expect(fn () => $refunds->recordGatewayRefund($refund->id, 'UTR123456', 1))->toThrow(DomainException::class, 'Enter the Razorpay refund ID');

    $refund->order->update(['payment_method' => PaymentMethod::CashOnDelivery]);
    expect(fn () => $refunds->recordGatewayRefund($refund->id, 'rfnd_Abc123456', 1))->toThrow(DomainException::class, 'not paid online');
});

test('a refund.processed webhook for a dashboard refund is matched to the pending refund by payment and amount', function () {
    ['order' => $order, 'refund' => $refund] = refusedRefund($this);

    $event = ['event' => 'refund.processed', 'payload' => ['refund' => ['entity' => ['id' => 'rfnd_FromDash1', 'payment_id' => 'pay_1', 'amount' => 149900, 'status' => 'processed']]]];
    postRazorpayWebhook($this, $event, RZP_WEBHOOK_SECRET, 'evt_dash_1')->assertOk();

    expect($refund->fresh())->status->toBe(RefundStatus::Paid)->gateway_refund_id->toBe('rfnd_FromDash1')
        ->and($order->fresh()->paymentLabel())->toBe('Refunded');
    Mail::assertQueued(RefundStatusMail::class);
});

test('a dashboard refund webhook for a smaller amount leaves the refund for admin', function () {
    ['refund' => $refund] = refusedRefund($this);

    $event = ['event' => 'refund.processed', 'payload' => ['refund' => ['entity' => ['id' => 'rfnd_Part1', 'payment_id' => 'pay_1', 'amount' => 50000, 'status' => 'processed']]]];
    postRazorpayWebhook($this, $event, RZP_WEBHOOK_SECRET, 'evt_dash_2')->assertOk();

    expect($refund->fresh()->status)->toBe(RefundStatus::Pending);
});

// docs/prompts/order-alerts.md, R2: the customer's payment timeline

test('the order page shows the payment story: paid, cancelled by you, refund started, refunded with a reference', function () {
    ['order' => $order, 'refund' => $refund, 'ctx' => $ctx] = refusedRefund($this, ['id' => 'rfnd_Dash123']);
    $page = fn () => $this->actingAs($ctx['customer'])->get(route('orders.show', ['order' => $order->order_number]))->assertOk();

    $page()->assertSeeHtml('data-test="payment-timeline"')
        ->assertSeeInOrder(['Paid ₹1,499 online', 'Order cancelled by you', 'Refund of ₹1,499 started', "We'll pay it to UPI:"])
        ->assertDontSee('ravi@okbank');

    app(CustomerRefundServiceInterface::class)->recordGatewayRefund($refund->id, 'rfnd_Dash123', Admin::factory()->create()->id);

    $page()->assertSeeInOrder(['Paid ₹1,499 online', 'Order cancelled by you', 'Refund of ₹1,499 started', 'Refunded ₹1,499 to your original payment method'])
        ->assertSee('Reference ••••ash123')
        ->assertSee('Banks usually take 5–7 working days');
});

test('a refund Razorpay is still processing shows as being refunded, and the reference is never shown in full', function () {
    fakeRazorpay(rzpPayment(), [], 'pending');
    ['order' => $order, 'ctx' => $ctx] = cancelPaidOnlineOrder($this);

    $this->actingAs($ctx['customer'])->get(route('orders.show', ['order' => $order->order_number]))->assertOk()
        ->assertSeeInOrder(['Paid ₹1,499 online', 'Refund of ₹1,499 started', 'Being refunded to your original payment method'])
        ->assertSee('Payment reference ••••')
        ->assertDontSee('pay_1 ', false);
});

// docs/prompts/order-alerts.md, R3: the owner's order alerts

function ownerAlerts(?array $kinds = null): void
{
    OrderAlertSetting::create(['recipients' => ['owner@example.com'], 'kinds' => $kinds ?? array_keys(OrderAlerts::KINDS)]);
}

function alertSent(string $headline): bool
{
    return Mail::queued(OrderAlertMail::class, fn ($m) => $m->hasTo('owner@example.com') && $m->headline === $headline)->isNotEmpty();
}

test('the owner hears about a paid order, its cancellation, and a refund Razorpay would not make by itself', function () {
    ownerAlerts();
    fakeRazorpay(rzpPayment(), [], 'processed', 400);
    ['order' => $order, 'sellerOrder' => $sellerOrder] = cancelPaidOnlineOrder($this);

    expect(alertSent('New order, paid online'))->toBeTrue()
        ->and(alertSent('Package cancelled by the customer'))->toBeTrue()
        ->and(alertSent('Refund needs your action'))->toBeTrue();

    $mail = Mail::queued(OrderAlertMail::class, fn ($m) => $m->headline === 'Refund needs your action')->first();
    $html = $mail->render();
    expect($html)->toContain($order->order_number)
        ->toContain(route('admin.orders.show', $order->id))
        ->toContain('Never both');
});

test('the owner hears when a refund made in Razorpay is recorded as paid', function () {
    ownerAlerts();
    ['refund' => $refund] = refusedRefund($this, ['id' => 'rfnd_Dash123']);
    app(CustomerRefundServiceInterface::class)->recordGatewayRefund($refund->id, 'rfnd_Dash123', Admin::factory()->create()->id);

    expect(alertSent('Refund paid'))->toBeTrue();
});

test('kinds switched off in admin are not sent', function () {
    ownerAlerts(['refund']);
    fakeRazorpay(rzpPayment(), [], 'processed', 400);
    cancelPaidOnlineOrder($this);

    expect(alertSent('New order, paid online'))->toBeFalse()
        ->and(alertSent('Package cancelled by the customer'))->toBeFalse()
        ->and(alertSent('Refund needs your action'))->toBeTrue();
});

test('without any alert address nothing is sent', function () {
    fakeRazorpay(rzpPayment());
    cancelPaidOnlineOrder($this);

    Mail::assertNotQueued(OrderAlertMail::class);
});

test('the admin order page lists every refund with its status and what to do, pending ones included', function () {
    ['order' => $order, 'refund' => $refund] = refusedRefund($this, ['id' => 'rfnd_Dash123']);
    $admin = paymentsStaff([AdminPermissions::ORDERS_VIEW, AdminPermissions::RETURNS_VIEW]);

    $this->actingAs($admin, 'admin')->get(route('admin.orders.show', $order))->assertOk()
        ->assertSeeHtml('data-test="order-refund"')
        ->assertSee('Refund Pending')
        ->assertSee('record the refund ID in Refunds')
        ->assertSee('UPI: ra')
        ->assertDontSee('ravi@okbank');

    app(CustomerRefundServiceInterface::class)->recordGatewayRefund($refund->id, 'rfnd_Dash123', Admin::factory()->create()->id);

    $this->actingAs($admin, 'admin')->get(route('admin.orders.show', $order))->assertOk()
        ->assertSee('Refunded')
        ->assertSee('Ref rfnd_Dash123')
        ->assertSee('Original payment method')
        ->assertDontSeeHtml('data-test="order-refund-todo"');
});

test('the owner hears when the customer adds or changes refund details, with the UPI masked', function () {
    ownerAlerts();
    ['refund' => $refund, 'ctx' => $ctx] = refusedRefund($this);

    expect(alertSent('Customer added refund details'))->toBeTrue();
    $html = Mail::queued(OrderAlertMail::class, fn ($m) => $m->headline === 'Customer added refund details')->first()->render();
    expect($html)->toContain('UPI: ra')->toContain('Never both')->not->toContain('ravi@okbank');

    app(CustomerRefundServiceInterface::class)->updatePayoutDetails($refund->id, $ctx['customer']->id, ['payout_method' => 'upi', 'upi_id' => 'ravi.new@okbank']);
    expect(alertSent('Customer changed refund details'))->toBeTrue();
});

// ---- Cancellation fee after a free window (docs/prompts/cancellation-fee.md, C1) ----

/** A paid online order (₹1,499) captured through the webhook with Razorpay's fee on it, or none. */
function paidWithFee($test, ?int $fee = 3538, ?int $tax = 540): array
{
    fakeRazorpay();
    $ctx = rzpCatalog();
    $order = placeOnlineOrder($ctx);
    startPayment($order);
    postRazorpayWebhook($test, capturedEvent(rzpPayment() + array_filter(['fee' => $fee, 'tax' => $tax], fn ($v) => $v !== null)))->assertOk();

    return ['order' => $order->fresh(), 'sellerOrder' => $order->sellerOrders()->sole(), 'payment' => Payment::where('order_id', $order->id)->sole()];
}

function cancellationSettings(bool $on, int $minutes = 60): void
{
    PaymentSetting::query()->update(['cancel_fee_enabled' => $on, 'cancel_free_minutes' => $minutes]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
}

test('the gateway\'s fee on a captured payment is saved, and filled in later when it was not known', function () {
    ['payment' => $payment] = paidWithFee($this);
    expect($payment->gateway_fee_paise)->toBe(3538)->and($payment->gateway_tax_paise)->toBe(540);

    // Captured without the fee (it can arrive later): reconciling fills it once, never overwrites
    $payment->update(['gateway_fee_paise' => null, 'gateway_tax_paise' => null]);
    $dto = new GatewayPaymentDto('pay_1', 'order_RZP1', PaymentAttemptStatus::Captured, 149900, feePaise: 3540, taxPaise: 540);
    app(OnlinePaymentService::class)->recordFees($payment, $dto);
    app(OnlinePaymentService::class)->recordFees($payment, new GatewayPaymentDto('pay_1', 'order_RZP1', PaymentAttemptStatus::Captured, 149900, feePaise: 9999, taxPaise: 1));
    expect($payment->fresh()->gateway_fee_paise)->toBe(3540);
});

test('switched off, cancelling is always free; switched on, free inside the window and the gateway fee after it', function () {
    ['sellerOrder' => $sellerOrder, 'payment' => $payment] = paidWithFee($this);
    $calc = app(CancellationFeeCalculator::class);

    // Off (the default): nothing kept, even days later
    $off = $calc->forSellerOrder($sellerOrder, now()->addDays(2));
    expect($off->paidOnline)->toBeTrue()->and($off->feePaise)->toBe(0)->and($off->refundPaise)->toBe(149900);

    cancellationSettings(true, 60);
    $captured = $payment->captured_at->toImmutable();
    $inside = $calc->forSellerOrder($sellerOrder, $captured->addMinutes(59));
    expect($inside->feePaise)->toBe(0)->and($inside->insideWindow($captured->addMinutes(59)))->toBeTrue()
        ->and($inside->freeUntil?->equalTo($captured->addMinutes(60)))->toBeTrue()
        ->and($inside->shareOfGatewayFeePaise)->toBe(3538);

    $after = $calc->forSellerOrder($sellerOrder, $captured->addMinutes(61));
    expect($after->feePaise)->toBe(3538)->and($after->feeReported)->toBeTrue()->and($after->refundPaise)->toBe(149900 - 3538)
        ->and($after->insideWindow($captured->addMinutes(61)))->toBeFalse();
});

test('without a reported fee the fallback 2% + 18% GST is used, and a package pays only its share', function () {
    ['sellerOrder' => $sellerOrder, 'payment' => $payment] = paidWithFee($this, null, null);
    cancellationSettings(true, 0);
    $calc = app(CancellationFeeCalculator::class);

    $fee = $calc->forSellerOrder($sellerOrder);
    expect($fee->feeReported)->toBeFalse()->and($fee->feePaise)->toBe((int) round(149900 * 0.02 * 1.18)); // ₹35.38

    // The payment also paid for another package of the same size: this one carries half the charge
    $payment->update(['amount_paise' => 299800, 'gateway_fee_paise' => 7076]);
    expect($calc->forSellerOrder($sellerOrder)->feePaise)->toBe(3538);
});

test('cash on delivery never has a cancellation fee', function () {
    fakeRazorpay();
    $ctx = rzpCatalog();
    cancellationSettings(true, 0);
    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $ctx['customer']->id, addressId: $ctx['address']->id, paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $ctx['listing']->id, 'qty' => 1]], expectedTotal: 149900, idempotencyKey: (string) Str::ulid(),
    ));

    $fee = app(CancellationFeeCalculator::class)->forSellerOrder($order->sellerOrders()->sole(), now()->addDay());
    expect($fee->paidOnline)->toBeFalse()->and($fee->feePaise)->toBe(0)->and($fee->freeUntil)->toBeNull();
});

test('admin sets the cancellation fee in payment settings; it starts switched off', function () {
    expect(app(PaymentSettingsService::class)->get()->cancelFeeEnabled)->toBeFalse();
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Payments cf '.uniqid(), 'admin');
    $role->givePermissionTo([AdminPermissions::PAYMENTS_MANAGE]);
    $admin->assignRole($role);

    Livewire::actingAs($admin->fresh(), 'admin')->test('pages::admin.payment-settings')
        ->assertSee('Cancellation fee')
        ->set('cancel_fee_enabled', true)->set('cancel_free_minutes', '99999')->call('saveCancellation')->assertHasErrors('cancel_free_minutes')
        ->set('cancel_free_minutes', '30')->set('cancel_fee_percent', '2')->set('cancel_fee_gst_percent', '18')->call('saveCancellation')->assertHasNoErrors();

    $settings = app(PaymentSettingsService::class)->get();
    expect($settings->cancelFeeEnabled)->toBeTrue()->and($settings->cancelFreeMinutes)->toBe(30)
        ->and($settings->codEnabled)->toBeTrue()->and($settings->onlineGateway)->toBe('razorpay'); // the rest untouched
});

// ---- C2: cancelling after the free window keeps the gateway charge ----

test('a customer cancelling after the free window is told the charge first, and refunded what they paid less it', function () {
    ['order' => $order, 'sellerOrder' => $sellerOrder, 'payment' => $payment] = paidWithFee($this);
    cancellationSettings(true, 60);
    $customer = User::find($order->user_id);
    $this->travelTo($payment->captured_at->addMinutes(61));

    Livewire::actingAs($customer)->test('pages::storefront.order-show', ['order' => $order->order_number])
        ->call('promptCancel', $sellerOrder->id)
        ->assertSeeHtml('data-test="cancel-fee-warning"')->assertSee('₹35.38')->assertSee('₹1,463.62')
        ->call('confirmCancel')
        ->assertSee('less the payment gateway charge of ₹35.38');

    $refund = CustomerRefund::where('source_type', OrderService::CANCELLATION_REFUND_SOURCE)->sole();
    expect((int) $refund->amount_paise)->toBe(149900 - 3538)->and($refund->cancellation_fee_paise)->toBe(3538);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/payments/pay_1/refund') && (int) $r['amount'] === 146362);

    $this->actingAs($customer)->get(route('orders.show', ['order' => $order->order_number]))->assertOk()
        ->assertSee('Refund of ₹1,463.62 started')->assertSee('payment gateway charge kept ₹35.38');
});

test('inside the free window, or with the switch off, the customer gets everything back', function () {
    ['order' => $order, 'sellerOrder' => $sellerOrder, 'payment' => $payment] = paidWithFee($this);
    cancellationSettings(true, 60);
    $customer = User::find($order->user_id);
    $this->travelTo($payment->captured_at->addMinutes(30));

    Livewire::actingAs($customer)->test('pages::storefront.order-show', ['order' => $order->order_number])
        ->call('promptCancel', $sellerOrder->id)->assertSeeHtml('data-test="cancel-free"')->assertSee('Free cancellation until');
    app(OrderService::class)->cancelSellerOrder($sellerOrder->fresh(), 'customer', $customer->id, 'Changed my mind');

    $refund = CustomerRefund::sole();
    expect((int) $refund->amount_paise)->toBe(149900)->and($refund->cancellation_fee_paise)->toBeNull();
});

test('the seller, admin or the system cancelling always refunds everything, even after the window', function (string $actor) {
    ['sellerOrder' => $sellerOrder, 'payment' => $payment] = paidWithFee($this);
    cancellationSettings(true, 0);
    $this->travelTo($payment->captured_at->addDay());

    app(OrderService::class)->cancelSellerOrder($sellerOrder->fresh(), $actor, 1, 'Out of stock');

    expect((int) CustomerRefund::sole()->amount_paise)->toBe(149900)->and(CustomerRefund::sole()->cancellation_fee_paise)->toBeNull();
})->with(['seller', 'admin', 'system']);

test('the refund email and the admin refunds list show the charge kept', function () {
    ['order' => $order, 'sellerOrder' => $sellerOrder] = paidWithFee($this);
    cancellationSettings(true, 0);
    app(OrderService::class)->cancelSellerOrder($sellerOrder->fresh(), 'customer', (int) $order->user_id, 'Changed my mind');
    $refund = CustomerRefund::sole();
    $refund->update(['status' => RefundStatus::Paid, 'paid_at' => now(), 'payout_method' => CustomerRefund::METHOD_ORIGINAL]);

    expect((new RefundStatusMail($refund->fresh()))->render())->toContain('payment gateway charge of ₹35.38 was kept');

    Livewire::actingAs(paymentsStaff([AdminPermissions::RETURNS_VIEW, AdminPermissions::REFUNDS_MANAGE]), 'admin')
        ->test('pages::admin.refunds-index')->set('status', 'all')
        ->assertSeeHtml('data-test="refund-fee-kept"')->assertSee('gateway charge kept ₹35.38');
});

// ---- C3: telling the customer before they pay ----

test('the rule in one sentence, only while the fee is switched on', function () {
    $calc = app(CancellationFeeCalculator::class);
    expect($calc->policyLine())->toBeNull();

    cancellationSettings(true, 60);
    expect($calc->policyLine())->toBe('Free cancellation for 1 hour after paying. After that, until your order is packed, the payment gateway charge (about 2.4%) is kept if you cancel.')
        ->and($calc->policyUrl())->toEndWith('/pages/return-policy')
        ->and(CancellationFeeCalculator::window(30))->toBe('30 minutes')
        ->and(CancellationFeeCalculator::window(120))->toBe('2 hours')
        ->and(CancellationFeeCalculator::window(2880))->toBe('2 days');
});

test('checkout says the cancellation rule next to online payment before the customer pays', function () {
    fakeRazorpay();
    $ctx = rzpCatalog();
    $intent = CheckoutIntent::create([
        'user_id' => $ctx['customer']->id, 'source' => 'cart', 'status' => 'pending', 'expires_at' => now()->addMinutes(30),
        'lines' => [['listing_id' => $ctx['listing']->id, 'qty' => 1, 'unit_price' => 149900, 'mrp' => 200000]],
    ]);
    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $intent->id])->assertDontSeeHtml('data-test="checkout-cancel-policy"');

    cancellationSettings(true, 60);
    Livewire::test('pages::storefront.checkout-summary', ['intent' => $intent->id])
        ->assertSeeHtml('data-test="checkout-cancel-policy"')->assertSee('Free cancellation for 1 hour after paying')->assertSee('Cancellation policy');
});

test('the order page counts down the free cancellation, then says what cancelling would keep', function () {
    ['order' => $order, 'payment' => $payment] = paidWithFee($this);
    cancellationSettings(true, 60);
    $customer = User::find($order->user_id);
    $page = fn () => $this->actingAs($customer)->get(route('orders.show', ['order' => $order->order_number]))->assertOk();

    $this->travelTo($payment->captured_at->addMinutes(10));
    $page()->assertSeeHtml('data-test="free-cancel-until"')->assertSee('Free cancellation until')->assertDontSeeHtml('data-test="cancel-fee-now"');

    $this->travelTo($payment->captured_at->addMinutes(61));
    $page()->assertSeeHtml('data-test="cancel-fee-now"')->assertSee('Cancelling now keeps the gateway charge of ₹35.38');

    cancellationSettings(false);
    $page()->assertDontSeeHtml('data-test="cancel-fee-now"')->assertDontSeeHtml('data-test="free-cancel-until"');
});

test('the confirmation email of an online order says until when cancelling is free', function () {
    ['order' => $order, 'payment' => $payment] = paidWithFee($this);

    expect((new CustomerOrderConfirmationMail($order))->render())->not->toContain('Free cancellation until');

    cancellationSettings(true, 60);
    $until = $payment->captured_at->toImmutable()->addMinutes(60)->setTimezone('Asia/Kolkata')->format('g:i A, j M Y');
    expect((new CustomerOrderConfirmationMail($order->fresh()))->render())->toContain('Free cancellation until '.$until)
        ->toContain('the payment gateway charge is kept if you cancel');
});

// ---- Hold, then capture (docs/prompts/hold-capture.md) ----

function holdOn(int $afterHours = 72): void
{
    PaymentSetting::query()->update(['hold_enabled' => true, 'hold_capture_after_hours' => $afterHours, 'hold_gateway_expiry_minutes' => 5760]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
}

/** A held online order: placed, paid (authorised through the webhook), not captured. */
function heldOrder($test, array $lines = [], ?array $ctx = null): array
{
    $ctx ??= rzpCatalog();
    $lines = $lines ?: [['listing_id' => $ctx['listing']->id, 'qty' => 1]];
    $total = array_sum(array_map(fn ($l) => Listing::find($l['listing_id'])->selling_price * $l['qty'], $lines));
    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $ctx['customer']->id, addressId: $ctx['address']->id, paymentMethod: 'online',
        lines: $lines, expectedTotal: $total, idempotencyKey: (string) Str::ulid(),
    ));
    startPayment($order);
    postRazorpayWebhook($test, ['event' => 'payment.authorized', 'payload' => ['payment' => ['entity' => rzpPayment('authorized', $total)]]])->assertOk();

    return ['order' => $order->fresh(), 'payment' => Payment::where('order_id', $order->id)->sole(), 'ctx' => $ctx];
}

test('switched on, a payment is held at checkout: the order is paid for everyone, but nothing is captured', function () {
    fakeRazorpay(rzpPayment() + ['fee' => 3538, 'tax' => 540]);
    holdOn();
    ['order' => $order, 'payment' => $payment] = heldOrder($this);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/orders') && ($r['payment']['capture'] ?? null) === 'manual'
        && ($r['payment']['capture_options']['manual_expiry_period'] ?? null) === 5760);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/capture'));

    expect($payment->capture_mode)->toBe('manual')->and($payment->status)->toBe(PaymentAttemptStatus::Authorized)
        ->and($payment->isHeld())->toBeTrue()->and($payment->held_at)->not->toBeNull()
        ->and((int) round($payment->held_at->diffInHours($payment->capture_by, true)))->toBe(72)
        ->and($order->status)->toBe(OrderStatus::Placed)->and($order->payment_status)->toBe(PaymentStatus::Completed)
        ->and($order->sellerOrders()->sole()->status)->toBe(SellerOrderStatus::Placed);
});

test('packing the order captures the held payment and records the gateway fee', function () {
    fakeRazorpay(rzpPayment() + ['fee' => 3538, 'tax' => 540]);
    holdOn();
    ['order' => $order, 'payment' => $payment] = heldOrder($this);
    $sellerOrder = $order->sellerOrders()->sole();

    app(OrderService::class)->transitionSellerOrderStatus($sellerOrder, SellerOrderStatus::Confirmed, 'seller', 1);
    expect($payment->fresh()->isHeld())->toBeTrue(); // confirming is not packing

    app(OrderService::class)->transitionSellerOrderStatus($sellerOrder->fresh(), SellerOrderStatus::Packed, 'seller', 1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/payments/pay_1/capture') && (int) $r['amount'] === 149900);
    $payment->refresh();
    expect($payment->status)->toBe(PaymentAttemptStatus::Captured)->and($payment->captured_at)->not->toBeNull()
        ->and($payment->gateway_fee_paise)->toBe(3538)->and($payment->flag)->toBeNull();

    // Razorpay's own "captured" webhook afterwards changes nothing and refunds nothing
    postRazorpayWebhook($this, capturedEvent(rzpPayment()), eventId: 'evt_cap')->assertOk();
    expect($payment->fresh()->flag)->toBeNull()->and(CustomerRefund::count())->toBe(0);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/refund'));
});

test('every package cancelled before capture: no gateway refund, the hold is released and the customer told', function () {
    fakeRazorpay(rzpPayment());
    holdOn();
    cancellationSettings(true, 0); // even with the fee on: nothing was charged, so nothing is kept
    ['order' => $order, 'payment' => $payment, 'ctx' => $ctx] = heldOrder($this);

    app(OrderService::class)->cancelSellerOrder($order->sellerOrders()->sole(), 'customer', $ctx['customer']->id, 'Changed my mind');

    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/refund') || str_contains($r->url(), '/capture'));
    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Paid)->and($refund->payout_method)->toBe(CustomerRefund::METHOD_HOLD_RELEASED)
        ->and((int) $refund->amount_paise)->toBe(149900)->and($refund->cancellation_fee_paise)->toBeNull()
        ->and($payment->fresh()->hold_released_at)->not->toBeNull()->and($payment->fresh()->isHeld())->toBeFalse();

    $this->actingAs($ctx['customer'])->get(route('orders.show', ['order' => $order->order_number]))->assertOk()
        ->assertSee('Payment hold of ₹1,499 released')->assertSee('You were never charged for it');
    expect((new RefundStatusMail($refund))->render())->toContain('was released')->not->toContain('Reference (UTR)');

    // The hourly job never captures it
    expect(app(HeldPaymentCapture::class)->run()['captured'])->toBe(0);
});

test('one package cancelled while held waits; it is refunded through Razorpay right after the other is packed', function () {
    fakeRazorpay(rzpPayment('captured', 299800));
    holdOn();
    $ctx = rzpCatalog();
    $second = rzpCatalog();
    ['order' => $order] = heldOrder($this, [['listing_id' => $ctx['listing']->id, 'qty' => 1], ['listing_id' => $second['listing']->id, 'qty' => 1]], $ctx);
    [$a, $b] = $order->sellerOrders()->orderBy('id')->get()->all();

    app(OrderService::class)->cancelSellerOrder($a, 'customer', $ctx['customer']->id, 'Changed my mind');
    $refund = CustomerRefund::sole();
    expect($refund->status)->toBe(RefundStatus::Pending)->and($refund->gateway_status)->toBe('awaiting_capture');
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/refund'));
    $this->actingAs($ctx['customer'])->get(route('orders.show', ['order' => $order->order_number]))->assertOk()
        ->assertSee('Refund will go out once your payment is confirmed');

    app(OrderService::class)->transitionSellerOrderStatus($b->fresh(), SellerOrderStatus::Packed, 'seller', 1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/capture') && (int) $r['amount'] === 299800);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/payments/pay_1/refund') && (int) $r['amount'] === 149900);
    expect($refund->fresh()->status)->toBe(RefundStatus::Paid)->and($refund->fresh()->payout_method)->toBe(CustomerRefund::METHOD_ORIGINAL);
});

test('the hourly job captures a held payment that reached its time, even with nothing packed', function () {
    fakeRazorpay(rzpPayment());
    holdOn(72);
    ['payment' => $payment] = heldOrder($this);

    $this->travel(71)->hours();
    expect(app(HeldPaymentCapture::class)->run()['captured'])->toBe(0);
    $this->travel(2)->hours();
    Artisan::call('payments:capture-held');
    expect($payment->fresh()->status)->toBe(PaymentAttemptStatus::Captured);
});

test('a hold Razorpay gave back before capture is flagged for the owner', function () {
    Http::fake([
        'api.razorpay.com/v1/orders' => fn (HttpRequest $request) => Http::response(['id' => 'order_RZP1', 'amount' => $request['amount'], 'currency' => 'INR']),
        'api.razorpay.com/v1/payments/*/capture' => Http::response(['error' => ['description' => 'This payment has already been refunded']], 400),
        'api.razorpay.com/v1/payments/*' => Http::response(rzpPayment('refunded') + ['captured' => false]),
    ]);
    holdOn();
    ['payment' => $payment] = heldOrder($this);

    app(OnlinePaymentService::class)->captureHeld($payment);

    $payment->refresh();
    expect($payment->status)->toBe(PaymentAttemptStatus::Expired)->and($payment->flag)->toBe(OnlinePaymentService::FLAG_HOLD_EXPIRED)
        ->and($payment->hold_released_at)->not->toBeNull();
});

test('admin sets hold, then capture; the Razorpay hold must outlast capture anyway after', function () {
    $admin = paymentsStaff([AdminPermissions::PAYMENTS_MANAGE]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.payment-settings')
        ->assertSee('Hold, then capture')
        ->set('hold_enabled', true)->set('hold_capture_after_hours', '96')->set('hold_gateway_expiry_minutes', '5760')
        ->call('saveHold')->assertHasErrors('hold_gateway_expiry_minutes')
        ->set('hold_capture_after_hours', '72')->call('saveHold')->assertHasNoErrors();

    $settings = app(PaymentSettingsService::class)->get();
    expect($settings->holdEnabled)->toBeTrue()->and($settings->holdCaptureAfterHours)->toBe(72)->and($settings->onlineGateway)->toBe('razorpay');
});

test('refund codes fit their columns (MariaDB refuses longer text; SQLite in tests does not)', function () {
    $methods = array_filter((new ReflectionClass(CustomerRefund::class))->getConstants(), fn ($v, $k) => str_starts_with($k, 'METHOD_'), ARRAY_FILTER_USE_BOTH);
    foreach ($methods as $name => $value) {
        expect(strlen($value))->toBeLessThanOrEqual(10, "{$name} is longer than payout_method (10)");
    }
    foreach (['awaiting_capture', 'hold_released'] as $gatewayStatus) {
        expect(strlen($gatewayStatus))->toBeLessThanOrEqual(20);
    }
    expect(strlen(Payment::CAPTURE_MANUAL))->toBeLessThanOrEqual(10);
});

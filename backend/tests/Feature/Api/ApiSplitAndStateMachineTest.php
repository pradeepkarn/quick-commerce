<?php

use App\Enums\SellerStatus;
use App\Models\CustomerApiToken;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderInvoice;
use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Orders\Events\OrderStatusChanged;
use App\Orders\Exceptions\OrderTransitionException;
use App\Orders\Services\AppOrderAdminActions;
use App\Orders\Services\OrderStateMachine;
use App\PhoneAuth\Contracts\SmsSender;
use App\Services\CustomerApiTokenService;
use App\Settlements\Models\SellerOrderSettlement;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;
use Database\Seeders\FeeScheduleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'sms.enabled' => true,
        'sms.driver' => 'log',
        'sms.otp_length' => 6,
        'catalog.declarations_required_from' => null,
    ]);
    $this->seed(FeeScheduleSeeder::class);

    $this->capturedOtp = null;
    app()->instance(SmsSender::class, new class($this) implements SmsSender
    {
        public function __construct(private object $test) {}

        public function sendOtp(string $phone, string $code): void
        {
            $this->test->capturedOtp = $code;
        }

        public function deliversToPhones(): bool
        {
            return false;
        }
    });
});

function splitTestOrder(User $customer, ?SellerProfile $seller = null, string $status = 'accepted', string $paymentMethod = 'cod'): CustomerOrder
{
    $product = makeSearchableProduct(['selling_price' => 10000, 'mrp' => 12000], $seller);
    $variant = $product->variants()->first();
    $listing = $variant->listings()->first();

    $order = CustomerOrder::query()->create([
        'order_number' => 'SP-'.random_int(10000, 99999),
        'user_id' => $customer->id,
        'store_id' => $listing->store_id,
        'merchant_id' => $listing->seller_profile_id,
        'store_snapshot' => testStoreSnapshot(testStore($listing->seller_profile_id)),
        'status' => $status,
        'payment_method' => $paymentMethod,
        'payment_status' => $paymentMethod === 'cod' ? 'pending' : 'paid',
        'grand_total' => 10500,
        'item_count' => 1,
        'bill_snapshot' => [
            'lines' => [
                ['code' => 'items', 'label' => 'Items total', 'amount' => 10000],
                ['code' => 'delivery_fee', 'label' => 'Delivery fee', 'amount' => 0],
                ['code' => 'handling_fee', 'label' => 'Handling fee', 'amount' => 500],
            ],
            'itemsMrp' => 12000,
            'itemsTotal' => 10000,
            'totalSavings' => 2000,
            'grandTotal' => 10500,
        ],
        'address_snapshot' => [
            'receiverName' => 'Test Buyer',
            'receiverPhone' => '9876500001',
            'houseDetails' => '10, Green Park',
            'area' => 'Sector 10',
            'city' => 'Noida',
            'location' => ['lat' => 28.57, 'lng' => 77.32],
        ],
        'timeline' => [['status' => $status, 'label' => OrderStateMachine::label($status), 'at' => now()->toIso8601String()]],
        'delivery_otp' => '4321',
    ]);

    $order->items()->create([
        'product_id' => $product->id,
        'product_variant_id' => $variant->id,
        'listing_id' => $listing->id,
        'qty' => 1,
        'unit_price' => 10000,
        'unit_mrp' => 12000,
        'line_total' => 10000,
        'line_mrp' => 12000,
        'product_snapshot' => ['id' => (string) $product->id, 'name' => $product->title],
        'variant_snapshot' => ['id' => (string) $variant->id, 'label' => '500 g', 'price' => 10000, 'mrp' => 12000],
    ]);

    return $order->load('items');
}

function verifyAppOtp($test, string $prefix, string $phone, ?string $app = null)
{
    $reqId = $test->postJson("{$prefix}/auth/otp/send", ['phone' => $phone])
        ->assertOk()
        ->json('data.requestId');

    $body = [
        'phone' => $phone,
        'requestId' => $reqId,
        'otp' => $test->capturedOtp,
        'deviceName' => 'Test Device',
    ];
    if ($app !== null) {
        $body['app'] = $app;
    }

    return $test->postJson("{$prefix}/auth/otp/verify", $body);
}

test('otp verify issues app-scoped tokens and refuses non-sellers and inactive riders with 403', function () {
    $customerRes = verifyAppOtp($this, '/api/v1/customer', '9876501001')->assertOk();
    expect(CustomerApiToken::query()->where('user_id', $customerRes->json('data.user.id'))->value('app'))->toBe('customer');

    // Unknown phone cannot get seller or rider token and does not create a user
    verifyAppOtp($this, '/api/v1/seller', '9876501002', 'seller')->assertForbidden();
    expect(User::query()->where('phone', '9876501002')->exists())->toBeFalse();

    verifyAppOtp($this, '/api/v1/rider', '9876501003', 'rider')->assertForbidden();
    expect(User::query()->where('phone', '9876501003')->exists())->toBeFalse();

    // A pending applicant signs in only to see their onboarding status: no seller work, no store actions
    $pendingSeller = SellerProfile::factory()->create(['status' => SellerStatus::Pending]);
    $pendingSeller->user->update(['phone' => '9876501004']);
    $pendingRes = verifyAppOtp($this, '/api/v1/seller', '9876501004', 'seller')->assertOk();
    expect($pendingRes->json('data.user.isSeller'))->toBeFalse();
    $this->withToken($pendingRes->json('data.token'))->getJson('/api/v1/seller/dashboard')->assertForbidden();
    $this->withToken($pendingRes->json('data.token'))->getJson('/api/v1/seller/onboarding')->assertOk()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.canWork', false);
    $this->withoutToken();

    $approvedSeller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $approvedSeller->user->update(['phone' => '9876501005']);
    $sellerRes = verifyAppOtp($this, '/api/v1/seller', '9876501005', 'seller')->assertOk();
    expect(CustomerApiToken::query()->where('user_id', $approvedSeller->user_id)->value('app'))->toBe('seller')
        ->and($sellerRes->json('data.user.isSeller'))->toBeTrue();

    // Inactive rider cannot get rider token; active rider can
    $inactiveRiderUser = User::factory()->create(['phone' => '9876501006']);
    Rider::create(['user_id' => $inactiveRiderUser->id, 'name' => 'Off', 'phone' => '9876501006', 'is_active' => false]);
    verifyAppOtp($this, '/api/v1/rider', '9876501006', 'rider')->assertForbidden();

    $activeRiderUser = User::factory()->create(['phone' => '9876501007']);
    Rider::create(['user_id' => $activeRiderUser->id, 'name' => 'On', 'phone' => '9876501007', 'is_active' => true]);
    $riderRes = verifyAppOtp($this, '/api/v1/rider', '9876501007', 'rider')->assertOk();
    expect(CustomerApiToken::query()->where('user_id', $activeRiderUser->id)->value('app'))->toBe('rider')
        ->and($riderRes->json('data.user.isRider'))->toBeTrue();
});

test('the API signed into decides the token\'s app; an "app" field that disagrees is refused', function () {
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $seller->user->update(['phone' => '9876501011']);

    // No "app" field: the seller API still gives a seller token
    verifyAppOtp($this, '/api/v1/seller', '9876501011')->assertOk();
    expect(CustomerApiToken::query()->where('user_id', $seller->user_id)->latest('id')->value('app'))->toBe('seller');

    // Asking for a seller token through the customer API (after the code resend wait)
    $this->travel(5)->minutes();
    verifyAppOtp($this, '/api/v1/customer', '9876501011', 'seller')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(CustomerApiToken::query()->where('user_id', $seller->user_id)->count())->toBe(1);
});

test('store staff sign in to the seller app with a one-time code, and lose it once removed', function () {
    $store = Store::factory()->create();
    $manager = User::factory()->create(['phone' => '9876501021', 'phone_verified_at' => now()]);
    $store->staff()->create(['user_id' => $manager->id, 'role' => StoreStaffRole::Manager]);

    verifyAppOtp($this, '/api/v1/seller', '9876501021', 'seller')->assertOk()->assertJsonPath('data.user.isSeller', true);

    StoreStaff::withoutGlobalScope(MerchantScope::class)->where('user_id', $manager->id)->delete();
    $this->travel(5)->minutes();
    verifyAppOtp($this, '/api/v1/seller', '9876501021', 'seller')->assertForbidden();
});

test('every seller and rider route returns 403 for a customer token and cross-app tokens are refused', function () {
    $customer = User::factory()->create(['phone' => '9876502001']);
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $riderUser = User::factory()->create(['phone' => '9876502002']);
    $rider = Rider::create(['user_id' => $riderUser->id, 'name' => 'Rider 1', 'phone' => '9876502002', 'is_active' => true]);

    $tokens = app(CustomerApiTokenService::class);
    $customerToken = $tokens->issue($customer, 'Customer', CustomerApiToken::APP_CUSTOMER)['plain'];
    $sellerToken = $tokens->issue($seller->user, 'Seller', CustomerApiToken::APP_SELLER)['plain'];
    $riderToken = $tokens->issue($riderUser, 'Rider', CustomerApiToken::APP_RIDER)['plain'];

    // Customer token refused on every seller & rider endpoint
    $sellerRoutes = [
        ['GET', '/api/v1/seller/me'],
        ['PATCH', '/api/v1/seller/me'],
        ['POST', '/api/v1/seller/auth/logout'],
        ['GET', '/api/v1/seller/dashboard'],
        ['GET', '/api/v1/seller/orders'],
        ['POST', '/api/v1/seller/orders/1/advance'],
        ['GET', '/api/v1/seller/product-types'],
        ['GET', '/api/v1/seller/products'],
        ['POST', '/api/v1/seller/products'],
        ['GET', '/api/v1/seller/products/barcode/123'],
        ['PATCH', '/api/v1/seller/listings/1'],
    ];
    foreach ($sellerRoutes as [$method, $uri]) {
        $this->withToken($customerToken)->json($method, $uri)->assertForbidden();
    }

    $riderRoutes = [
        ['GET', '/api/v1/rider/me'],
        ['PATCH', '/api/v1/rider/me'],
        ['POST', '/api/v1/rider/auth/logout'],
        ['GET', '/api/v1/rider/profile'],
        ['POST', '/api/v1/rider/online'],
        ['POST', '/api/v1/rider/location'],
        ['GET', '/api/v1/rider/orders/available'],
        ['GET', '/api/v1/rider/orders/active'],
        ['POST', '/api/v1/rider/orders/1/accept'],
        ['POST', '/api/v1/rider/orders/1/status'],
    ];
    foreach ($riderRoutes as [$method, $uri]) {
        $this->withToken($customerToken)->json($method, $uri)->assertForbidden();
    }

    // Seller token refused on rider and customer endpoints
    $this->withToken($sellerToken)->getJson('/api/v1/rider/profile')->assertForbidden();
    $this->withToken($sellerToken)->withHeader('X-Store-Id', 'store-1')->getJson('/api/v1/customer/cart')->assertForbidden();
    $this->withToken($sellerToken)->postJson('/api/v1/customer/orders', [])->assertForbidden();

    // Rider token refused on seller and customer endpoints
    $this->withToken($riderToken)->getJson('/api/v1/seller/orders')->assertForbidden();
    $this->withToken($riderToken)->withHeader('X-Store-Id', 'store-1')->getJson('/api/v1/customer/cart')->assertForbidden();

    // Losing approval after token issuance immediately returns 403 (suspended merchants may still finish orders)
    $seller->update(['status' => SellerStatus::Rejected]);
    $this->withToken($sellerToken)->getJson('/api/v1/seller/dashboard')->assertForbidden();

    $rider->update(['is_active' => false]);
    $this->withToken($riderToken)->getJson('/api/v1/rider/profile')->assertForbidden();
});

test('seller can only advance COD placed through packed and cannot assign or deliver orders', function () {
    Event::fake([OrderStatusChanged::class]);

    $customer = User::factory()->create(['phone' => '9876503001']);
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $sellerToken = app(CustomerApiTokenService::class)->issue($seller->user, 'Seller', CustomerApiToken::APP_SELLER)['plain'];

    // Online "placed" (unpaid) cannot be accepted by seller
    $onlineOrder = splitTestOrder($customer, $seller, 'placed', 'upi');
    $this->withToken($sellerToken)->postJson("/api/v1/seller/orders/{$onlineOrder->id}/advance")->assertStatus(409);

    // COD "placed" -> accepted -> picking -> packed, then stops
    $codOrder = splitTestOrder($customer, $seller, 'placed', 'cod');
    $this->withToken($sellerToken)->postJson("/api/v1/seller/orders/{$codOrder->id}/advance")
        ->assertOk()->assertJsonPath('data.status', 'accepted');
    $this->withToken($sellerToken)->postJson("/api/v1/seller/orders/{$codOrder->id}/advance")
        ->assertOk()->assertJsonPath('data.status', 'picking');
    $this->withToken($sellerToken)->postJson("/api/v1/seller/orders/{$codOrder->id}/advance")
        ->assertOk()->assertJsonPath('data.status', 'packed')
        ->assertJsonPath('data.nextStatus', null);

    // Seller cannot advance past packed (rider_assigned / picked_up / arriving / delivered)
    $this->withToken($sellerToken)->postJson("/api/v1/seller/orders/{$codOrder->id}/advance")->assertStatus(409);

    $sm = app(OrderStateMachine::class);
    foreach (['rider_assigned', 'picked_up', 'arriving', 'delivered'] as $forbiddenTo) {
        expect(fn () => $sm->transition($codOrder->fresh(), $forbiddenTo, OrderStateMachine::ACTOR_SELLER))
            ->toThrow(OrderTransitionException::class);
    }

    Event::assertDispatched(OrderStatusChanged::class, 3);
});

test('rider transitions enforce assignment, OTP on delivery, and settle + invoice exactly once', function () {
    $customer = User::factory()->create(['phone' => '9876504001']);
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $order = splitTestOrder($customer, $seller, 'packed', 'cod');

    $rider1User = User::factory()->create(['phone' => '9876504002']);
    Rider::create(['user_id' => $rider1User->id, 'name' => 'R1', 'phone' => '9876504002', 'is_active' => true, 'is_online' => true]);
    $rider2User = User::factory()->create(['phone' => '9876504003']);
    Rider::create(['user_id' => $rider2User->id, 'name' => 'R2', 'phone' => '9876504003', 'is_active' => true, 'is_online' => true]);

    $tokens = app(CustomerApiTokenService::class);
    $r1Token = $tokens->issue($rider1User, 'R1', CustomerApiToken::APP_RIDER)['plain'];
    $r2Token = $tokens->issue($rider2User, 'R2', CustomerApiToken::APP_RIDER)['plain'];

    // R1 accepts
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/accept")
        ->assertOk()->assertJsonPath('data.status', 'rider_assigned');

    // R2 cannot accept or update R1's order
    $this->withToken($r2Token)->postJson("/api/v1/rider/orders/{$order->id}/accept")->assertStatus(409);
    $this->withToken($r2Token)->postJson("/api/v1/rider/orders/{$order->id}/status", ['status' => 'picked_up'])->assertForbidden();

    // R1 cannot jump straight to delivered before pickup
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/status", [
        'status' => 'delivered', 'deliveryOtp' => '4321',
    ])->assertStatus(409);

    // R1 picks up -> arriving
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/status", ['status' => 'picked_up'])
        ->assertOk()->assertJsonPath('data.status', 'picked_up');
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/status", ['status' => 'arriving'])
        ->assertOk()->assertJsonPath('data.status', 'arriving');

    // Delivered without OTP or wrong OTP fails with 422
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/status", ['status' => 'delivered'])->assertStatus(422);
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/status", ['status' => 'delivered', 'deliveryOtp' => '0000'])->assertStatus(422);

    // Delivered with correct OTP succeeds, marks COD paid, settles seller once, and issues GST invoices
    $this->withToken($r1Token)->postJson("/api/v1/rider/orders/{$order->id}/status", ['status' => 'delivered', 'deliveryOtp' => '4321'])
        ->assertOk()->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.paymentStatus', 'paid');

    expect(SellerOrderSettlement::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(CustomerOrderInvoice::query()->where('customer_order_id', $order->id)->count())->toBeGreaterThanOrEqual(1);
});

test('system and admin transitions go through OrderStateMachine and direct cancel/refund transitions are rejected', function () {
    $customer = User::factory()->create(['phone' => '9876505001']);
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $order = splitTestOrder($customer, $seller, 'placed', 'upi');

    $sm = app(OrderStateMachine::class);
    $accepted = $sm->transition($order, 'accepted', OrderStateMachine::ACTOR_SYSTEM);
    expect($accepted->status)->toBe('accepted');

    expect(fn () => $sm->transition($accepted, 'cancelled', OrderStateMachine::ACTOR_ADMIN))
        ->toThrow(OrderTransitionException::class);
    expect(fn () => $sm->transition($accepted, 'refunded', OrderStateMachine::ACTOR_SYSTEM))
        ->toThrow(OrderTransitionException::class);

    $adminActions = app(AppOrderAdminActions::class);
    $current = $accepted;
    foreach (['picking', 'packed', 'rider_assigned', 'picked_up', 'arriving', 'delivered'] as $expectedNext) {
        $current = $adminActions->advance($current, $current->status);
        expect($current->status)->toBe($expectedNext);
    }

    expect(SellerOrderSettlement::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(CustomerOrderInvoice::query()->where('customer_order_id', $order->id)->count())->toBeGreaterThanOrEqual(1);
});

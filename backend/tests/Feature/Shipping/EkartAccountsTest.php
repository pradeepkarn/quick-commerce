<?php

use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Contracts\ShipmentServiceInterface;
use App\Shipping\Drivers\EkartCarrierDriver;
use App\Shipping\Models\SellerShippingProfile;
use App\Shipping\Models\Shipment;
use App\Shipping\Services\EkartBulkOrderCsv;
use App\Shipping\Support\CarrierLabel;
use App\Shipping\Support\CarrierPriceQuote;
use App\Shipping\Support\ShippingZone;
use App\Support\AdminPermissions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

const EKART_BASE = 'https://app.elite.ekartlogistics.in';

function ekartTestSeller(?User $user = null): SellerProfile
{
    return SellerProfile::factory()->approved()->create([
        'user_id' => ($user ?? User::factory()->create())->id,
        'pickup_address_line1' => 'Plot 45, Sector 5',
        'pickup_city' => 'Bengaluru',
        'pickup_state' => 'Karnataka',
        'pickup_postal_code' => '560001',
    ]);
}

function ekartTestSellerOrder(SellerProfile $seller, string $city, string $pincode, string $state, bool $cod = false): SellerOrder
{
    $order = Order::create([
        'order_number' => 'KH-'.strtoupper(Str::random(8)),
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => (string) Str::ulid(),
        'status' => OrderStatus::Placed,
        'delivery_address' => ['name' => 'Buyer', 'phone' => '9876543210', 'address_line' => 'Flat 2', 'city' => $city, 'state' => $state, 'pincode' => $pincode],
        'delivery_state' => $state,
        'payment_method' => $cod ? PaymentMethod::CashOnDelivery : PaymentMethod::Online,
        'payment_status' => $cod ? PaymentStatus::Pending : PaymentStatus::Completed,
        'items_mrp_total' => 25000,
        'discount_total' => 0,
        'delivery_fee' => 0,
        'grand_total' => 25000,
        'placed_at' => now(),
    ]);

    return SellerOrder::create([
        'order_id' => $order->id,
        'seller_profile_id' => $seller->id,
        'seller_store_name' => 'Store',
        'status' => SellerOrderStatus::Packed,
        'subtotal' => 25000,
        'discount_total' => 0,
        'grand_total' => 25000,
        'placed_at' => now(),
    ]);
}

function fakeEkartApi(): void
{
    Http::fake([
        EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 'tok'], 200),
        EKART_BASE.'/api/v2/address' => Http::response(['status' => true, 'remark' => 'ok'], 200),
        EKART_BASE.'/api/v1/package/create' => Http::response(['status' => true, 'tracking_id' => 'EK123', 'barcodes' => ['wbn' => 'W123']], 200),
        EKART_BASE.'/api/v1/package/label*' => Http::response('%PDF-1.4', 200),
        EKART_BASE.'/api/v1/package/cancel*' => Http::response(['status' => true], 200),
    ]);
}

function shippingAdmin(): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Shipping Manager', 'admin');
    $role->syncPermissions([AdminPermissions::SHIPPING_VIEW, AdminPermissions::SHIPPING_MANAGE]);
    $admin->assignRole($role);

    return $admin;
}

function useEkartAccounts(): CarrierManagerInterface
{
    config([
        'shipping.default' => 'ekart',
        'shipping.safe_mode' => false,
        'shipping.ekart.client_id' => '',
        'shipping.ekart_account_mode' => 'cheapest',
        'shipping.expected_rto_percent' => ['prepaid' => 0, 'cod' => 0],
        'shipping.ekart_accounts.flat.client_id' => 'flat-client',
        'shipping.ekart_accounts.flat.username' => 'flat-user',
        'shipping.ekart_accounts.flat.password' => 'flat-pass',
        'shipping.ekart_accounts.tiered.client_id' => 'tiered-client',
        'shipping.ekart_accounts.tiered.username' => 'tiered-user',
        'shipping.ekart_accounts.tiered.password' => 'tiered-pass',
    ]);

    app()->forgetInstance(CarrierManagerInterface::class);

    return app(CarrierManagerInterface::class);
}

function quote(string $account, int $grams, string $zone, bool $isCod = false, int $codPaise = 0): CarrierPriceQuote
{
    return CarrierPriceQuote::fromPricing(
        'ekart:'.$account, $account, config("shipping.ekart_accounts.{$account}.pricing"), $grams, $zone, $isCod, $codPaise, 0,
    );
}

test('zones are worked out from pickup and delivery PIN codes', function (string $from, string $to, string $zone) {
    expect(ShippingZone::between($from, 'Pickup City', $to, 'Drop City'))->toBe($zone);
})->with([
    'same sorting district' => ['560001', '560038', ShippingZone::LOCAL],
    'same postal zone' => ['560001', '575001', ShippingZone::ZONAL],
    'metro to metro' => ['560001', '110001', ShippingZone::METRO],
    'rest of India' => ['560001', '226001', ShippingZone::ROI],
    'North East' => ['560001', '781001', ShippingZone::NE_JK],
    'Jammu & Kashmir' => ['110001', '190001', ShippingZone::NE_JK],
]);

test('the same city name counts as local', function () {
    expect(ShippingZone::between('400001', 'Mumbai', '401101', ' mumbai '))->toBe(ShippingZone::LOCAL);
});

test('flat plan: ₹90 up to 2 kg, then ₹35 per additional kg, no COD charge', function () {
    expect(quote('flat', 500, 'roi')->totalPaise())->toBe(9000)
        ->and(quote('flat', 2000, 'ne_jk')->totalPaise())->toBe(9000)
        ->and(quote('flat', 2001, 'roi')->totalPaise())->toBe(12500)
        ->and(quote('flat', 3000, 'roi')->totalPaise())->toBe(12500)
        ->and(quote('flat', 3500, 'roi')->totalPaise())->toBe(16000)
        ->and(quote('flat', 1000, 'roi', true, 500000)->codPaise)->toBe(0);
});

test('tiered plan: first 500 g by zone plus each additional 500 g, COD ₹30 or 2%', function () {
    expect(quote('tiered', 500, 'local')->totalPaise())->toBe(2800)
        ->and(quote('tiered', 501, 'local')->totalPaise())->toBe(5300)
        ->and(quote('tiered', 1000, 'metro')->totalPaise())->toBe(8100)
        ->and(quote('tiered', 3000, 'roi')->totalPaise())->toBe(4900 + 5 * 4700)
        ->and(quote('tiered', 500, 'ne_jk')->totalPaise())->toBe(7100)
        ->and(quote('tiered', 500, 'roi', true, 100000)->codPaise)->toBe(3000)
        ->and(quote('tiered', 500, 'roi', true, 250000)->codPaise)->toBe(5000);
});

test('expected RTO adds the forward charge again on the tiered plan only', function () {
    $pricing = fn (string $a) => config("shipping.ekart_accounts.{$a}.pricing");

    expect(CarrierPriceQuote::fromPricing('ekart:tiered', 't', $pricing('tiered'), 500, 'roi', true, 100000, 20)->expectedRtoPaise)->toBe(980)
        ->and(CarrierPriceQuote::fromPricing('ekart:flat', 'f', $pricing('flat'), 500, 'roi', true, 100000, 20)->expectedRtoPaise)->toBe(0);
});

test('each package is quoted on every account and the cheapest comes first', function () {
    $manager = useEkartAccounts();

    $light = $manager->quotesFor(500, '560001', 'Bengaluru', '560038', 'Bengaluru', false, 0);
    $heavy = $manager->quotesFor(3000, '560001', 'Bengaluru', '226001', 'Lucknow', false, 0);
    $nePrepaid = $manager->quotesFor(500, '560001', 'Bengaluru', '781001', 'Guwahati', false, 0);
    $neCod = $manager->quotesFor(500, '560001', 'Bengaluru', '781001', 'Guwahati', true, 100000);

    expect($light[0]->provider)->toBe('ekart:tiered')
        ->and($heavy[0]->provider)->toBe('ekart:flat')
        ->and($nePrepaid[0]->provider)->toBe('ekart:tiered') // ₹71 against ₹90
        ->and($neCod[0]->provider)->toBe('ekart:flat'); // ₹71 + ₹30 COD against ₹90
});

test('EKART_ACCOUNT_MODE sends every package to one account', function () {
    $manager = useEkartAccounts();
    config(['shipping.ekart_account_mode' => 'flat']);

    $quotes = $manager->quotesFor(500, '560001', 'Bengaluru', '560038', 'Bengaluru', false, 0);

    expect($quotes)->toHaveCount(1)
        ->and($quotes[0]->provider)->toBe('ekart:flat');
});

test('an account without a client ID is not used for new packages', function () {
    $manager = useEkartAccounts();
    config(['shipping.ekart_accounts.tiered.client_id' => '']);

    expect($manager->providersFor())->toBe(['ekart:flat'])
        ->and($manager->quotesFor(500, '560001', 'Bengaluru', '560038', 'Bengaluru', false, 0)[0]->provider)->toBe('ekart:flat');
});

test('without Ekart accounts the single EKART_* login is used as before', function () {
    config(['shipping.ekart_accounts.flat.client_id' => '', 'shipping.ekart_accounts.tiered.client_id' => '']);
    app()->forgetInstance(CarrierManagerInterface::class);
    $manager = app(CarrierManagerInterface::class);

    expect($manager->providersFor('ekart'))->toBe(['ekart'])
        ->and($manager->driver('ekart')->name())->toBe('ekart');
});

test('each account driver logs in with its own credentials and keeps its name', function () {
    $manager = useEkartAccounts();
    Http::fake([EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 'tok'], 200)]);

    $tiered = $manager->driver('ekart:tiered');
    expect($tiered)->toBeInstanceOf(EkartCarrierDriver::class)
        ->and($tiered->name())->toBe('ekart:tiered');

    $tiered->getAccessToken();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/auth/token/tiered-client') && $r['username'] === 'tiered-user');
    expect(CarrierLabel::for('ekart:tiered'))->toBe('Ekart');
});

test('a rejected Ekart login is sent once and then paused', function () {
    $manager = useEkartAccounts();
    Http::fake([EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['message' => 'bad credentials'], 401)]);

    $driver = $manager->driver('ekart:flat');

    expect(fn () => $driver->getAccessToken())->toThrow(DomainException::class, 'authentication failed')
        ->and(fn () => $driver->getAccessToken())->toThrow(DomainException::class, 'login is paused');
    Http::assertSentCount(1);
});

test('a package is booked on the cheapest account and remembers it', function () {
    useEkartAccounts();

    fakeEkartApi();

    $seller = ekartTestSeller();
    $sellerOrder = fn (string $city, string $pincode, string $state) => ekartTestSellerOrder($seller, $city, $pincode, $state);

    $service = app(ShipmentServiceInterface::class);

    // 400 g across town: tiered local ₹28 beats flat ₹90
    $light = $service->createShipmentForSellerOrder($sellerOrder('Bengaluru', '560038', 'Karnataka')->id, 400, 10, 10, 5);
    // 3 kg to Lucknow: flat ₹125 beats tiered ₹284
    $heavy = $service->createShipmentForSellerOrder($sellerOrder('Lucknow', '226001', 'Uttar Pradesh')->id, 3000, 20, 20, 10);

    expect($light->provider)->toBe('ekart:tiered')
        ->and($light->estimated_carrier_charges_paise)->toBe(2800)
        ->and($light->carrierLabel())->toBe('Ekart')
        ->and($heavy->provider)->toBe('ekart:flat')
        ->and($heavy->estimated_carrier_charges_paise)->toBe(12500)
        ->and(SellerShippingProfile::where('seller_profile_id', $seller->id)->pluck('provider')->sort()->values()->all())
        ->toBe(['ekart:flat', 'ekart:tiered']);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/v1/package/create') && $r->hasHeader('Authorization', 'Bearer tok'));
});

test('an Ekart webhook signed with any account secret is accepted', function () {
    config([
        'shipping.ekart.webhook_header' => 'X-Ekart-Signature',
        'shipping.ekart.webhook_algorithm' => 'sha256',
        'shipping.ekart.webhook_secret' => '',
        'shipping.ekart_accounts.flat.webhook_secret' => 'flat-secret',
        'shipping.ekart_accounts.tiered.webhook_secret' => 'tiered-secret',
    ]);

    $body = json_encode(['id' => 'UNKNOWN-AWB', 'status' => 'In Transit']);
    $send = fn (string $secret) => $this->call('POST', '/webhooks/shipping/ekart', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_EKART_SIGNATURE' => hash_hmac('sha256', $body, $secret),
    ], $body);

    $send('tiered-secret')->assertOk();
    $send('flat-secret')->assertOk();
    $send('wrong-secret')->assertStatus(401);
});

test('a seller\'s Ready to ship only sends the box details: no courier call', function () {
    useEkartAccounts();
    fakeEkartApi();

    $sellerUser = User::factory()->create();
    $seller = ekartTestSeller($sellerUser);
    $sellerOrder = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');

    Livewire::actingAs($sellerUser)
        ->test('pages::seller.orders-show', ['sellerOrder' => $sellerOrder->id])
        ->call('openReadyToShipModal')
        ->set('boxWeightGrams', 3000)
        ->set('boxLengthCm', 20)
        ->set('boxWidthCm', 20)
        ->set('boxHeightCm', 10)
        ->call('manifestShipment')
        ->assertHasNoErrors();

    Http::assertNothingSent();

    $shipment = Shipment::where('seller_order_id', $sellerOrder->id)->sole();
    expect($shipment->booking_status)->toBe(Shipment::BOOKING_PENDING)
        ->and($shipment->awb)->toBeNull()
        ->and($shipment->provider)->toBe('ekart:flat') // suggested: cheapest for 3 kg
        ->and($shipment->estimated_carrier_charges_paise)->toBe(12500)
        ->and($shipment->chargeable_weight_grams)->toBe(3000)
        ->and($sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Packed);

    // Sending again before booking updates the same request
    app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 400, 10, 10, 5);
    expect(Shipment::where('seller_order_id', $sellerOrder->id)->count())->toBe(1)
        ->and($shipment->fresh()->provider)->toBe('ekart:tiered');
    Http::assertNothingSent();

    // Registering a warehouse is not a seller action either
    Livewire::actingAs($sellerUser)
        ->test('pages::seller.orders-show', ['sellerOrder' => $sellerOrder->id])
        ->call('registerWarehouseAction');
    Http::assertNothingSent();
});

test('admin staff see each account\'s price and book on the account they choose', function () {
    useEkartAccounts();
    fakeEkartApi();

    $seller = ekartTestSeller();
    $sellerOrder = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);

    $page = Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.shipments-show', ['shipment' => $shipment->id])
        ->assertSee('Book with courier')
        ->assertSee('Ekart Flat')
        ->assertSee('Ekart Tiered');

    expect(collect($page->instance()->bookingQuotes)->map(fn ($q) => [$q->provider, $q->totalPaise()])->all())
        ->toBe([['ekart:flat', 12500], ['ekart:tiered', 28400]]);

    // Admin picks the dearer account on purpose
    $page->set('bookProvider', 'ekart:tiered')->call('bookWithCourier');

    $shipment->refresh();
    expect($shipment->isBooked())->toBeTrue()
        ->and($shipment->awb)->toBe('EK123')
        ->and($shipment->provider)->toBe('ekart:tiered')
        ->and($shipment->estimated_carrier_charges_paise)->toBe(28400)
        ->and($shipment->label_path)->not->toBeNull()
        ->and($sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Shipped);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/auth/token/tiered-client'));
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/auth/token/flat-client'));
});

test('a failed admin booking is kept for retry', function () {
    useEkartAccounts();
    Http::fake([
        EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 'tok'], 200),
        EKART_BASE.'/api/v2/address' => Http::response(['status' => true], 200),
        EKART_BASE.'/api/v1/package/create' => Http::response(['status' => false, 'remark' => 'Pincode not serviceable'], 422),
    ]);

    $sellerOrder = ekartTestSellerOrder(ekartTestSeller(), 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);

    $summary = app(ShipmentServiceInterface::class)->bookShipment($shipment->id);

    expect($summary->awb)->toBeNull()
        ->and($shipment->fresh()->booking_status)->toBe(Shipment::BOOKING_FAILED)
        ->and($shipment->fresh()->booking_error)->not->toBeEmpty()
        ->and($sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Packed);
});

test('a seller can withdraw a pickup request but not cancel a booked package', function () {
    useEkartAccounts();
    fakeEkartApi();
    $service = app(ShipmentServiceInterface::class);

    $sellerUser = User::factory()->create();
    $seller = ekartTestSeller($sellerUser);
    $sellerOrder = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');

    $request = $service->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    $service->cancelShipment($request->id, 'seller', $sellerUser->id);
    expect($request->fresh()->status->value)->toBe('cancelled');
    Http::assertNothingSent();

    $booked = $service->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    $service->bookShipment($booked->id);

    expect(fn () => $service->cancelShipment($booked->id, 'seller', $sellerUser->id))
        ->toThrow(DomainException::class, 'contact the Khilauna team');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/package/cancel'));
});

test('admin cancelling a booked package sends the AWB to Ekart, and stops if Ekart refuses', function () {
    fakeEkartApi();
    $service = app(ShipmentServiceInterface::class);
    $seller = ekartTestSeller(User::factory()->create());
    $sellerOrder = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');
    $booked = $service->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    // A parcel booked on Ekart
    $booked->forceFill(['provider' => 'ekart', 'awb' => 'EK123', 'booking_status' => Shipment::BOOKING_BOOKED])->save();
    $awb = 'EK123';

    // Ekart refuses: the shipment stays booked and admin is told
    Http::swap(new Factory);
    Http::fake([
        EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 't', 'token_type' => 'Bearer', 'expires_in' => 86400], 200),
        EKART_BASE.'/api/v1/package/cancel*' => Http::response(['description' => 'Shipment already picked up'], 400),
    ]);
    expect(fn () => $service->cancelShipment($booked->id, 'admin', 1))->toThrow(DomainException::class, "did not cancel AWB {$awb}. Ekart said: Shipment already picked up");
    expect($booked->fresh()->status->value)->not->toBe('cancelled');
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/package/cancel?tracking_id='.$awb));
});

test('a seller downloads only a saved label; fetching one from the courier is for admin staff', function () {
    useEkartAccounts();
    fakeEkartApi();

    $sellerUser = User::factory()->create();
    $seller = ekartTestSeller($sellerUser);
    $sellerOrder = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    $shipment->update(['awb' => 'EK999', 'booking_status' => Shipment::BOOKING_BOOKED, 'label_path' => null]);

    $this->actingAs($sellerUser)->get(route('shipping.shipments.label', $shipment->id))->assertNotFound();
    Http::assertNothingSent();
});

test('with seller direct booking switched on, Ready to ship books the courier straight away', function () {
    useEkartAccounts();
    fakeEkartApi();
    config(['shipping.seller_direct_booking' => true]);

    $sellerUser = User::factory()->create();
    $sellerOrder = ekartTestSellerOrder(ekartTestSeller($sellerUser), 'Lucknow', '226001', 'Uttar Pradesh');

    Livewire::actingAs($sellerUser)
        ->test('pages::seller.orders-show', ['sellerOrder' => $sellerOrder->id])
        ->call('openReadyToShipModal')
        ->set('boxWeightGrams', 3000)
        ->set('boxLengthCm', 20)
        ->set('boxWidthCm', 20)
        ->set('boxHeightCm', 10)
        ->call('manifestShipment');

    $shipment = Shipment::where('seller_order_id', $sellerOrder->id)->sole();
    expect($shipment->awb)->toBe('EK123')
        ->and($shipment->provider)->toBe('ekart:flat')
        ->and($sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Shipped);
});

test('admin staff register a seller\'s pickup address on every Ekart account and see where it stands', function () {
    useEkartAccounts();
    fakeEkartApi();
    $seller = ekartTestSeller();

    $page = Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.seller-pickup', ['sellerProfile' => $seller])
        ->assertSee('Plot 45, Sector 5')
        ->assertSee('Ekart Flat')
        ->assertSee('Ekart Tiered')
        ->assertSee('Not registered');
    Http::assertNothingSent();

    $page->set('contactPhone', '98765 43210')
        ->call('register')
        ->assertHasNoErrors()
        ->assertSee('Registered with Ekart Flat (WH-'.$seller->id.'), Ekart Tiered (WH-'.$seller->id.')');

    Http::assertSentCount(4); // a login and an address per account
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v2/address') && $r['phone'] === 9876543210 && $r['alias'] === 'WH-'.$seller->id);
    expect(SellerShippingProfile::where('seller_profile_id', $seller->id)->where('is_registered', true)->pluck('provider')->sort()->values()->all())
        ->toBe(['ekart:flat', 'ekart:tiered']);

    $page->assertSee('current address');
});

test('a rejected registration shows the courier\'s reason', function () {
    useEkartAccounts();
    Http::fake([
        EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 'tok'], 200),
        EKART_BASE.'/api/v2/address' => Http::response(['message' => 'Invalid pincode'], 400),
    ]);
    $seller = ekartTestSeller();

    Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.seller-pickup', ['sellerProfile' => $seller])
        ->set('contactPhone', '9876543210')
        ->call('register', 'ekart:flat')
        ->assertSee('Not registered: Ekart Flat')
        ->assertSee('Invalid pincode')
        ->assertSee('Failed');

    expect(SellerShippingProfile::where('seller_profile_id', $seller->id)->sole()->provider)->toBe('ekart:flat');
});

test('the contact phone must be a mobile number', function () {
    useEkartAccounts();
    fakeEkartApi();

    Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.seller-pickup', ['sellerProfile' => ekartTestSeller()])
        ->set('contactPhone', '12345')
        ->call('register')
        ->assertHasErrors('contactPhone');

    Http::assertNothingSent();
});

test('admin staff see the addresses the courier has on file for the seller', function () {
    useEkartAccounts();
    $seller = ekartTestSeller();
    Http::fake([
        EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 'tok'], 200),
        EKART_BASE.'/api/v2/addresses' => Http::response([
            ['alias' => 'WH-'.$seller->id, 'address_line1' => 'Plot 45, Sector 5', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pincode' => 560001, 'phone' => 9876543210],
            ['alias' => 'WH-'.$seller->id.'-a1b2c3d4', 'address_line1' => 'Old Godown', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pincode' => 560002, 'phone' => 9876543210],
            ['alias' => 'WH-'.($seller->id + 1000), 'address_line1' => 'Another seller', 'pincode' => 110001, 'phone' => 9999999999],
        ], 200),
    ]);

    Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.seller-pickup', ['sellerProfile' => $seller])
        ->call('checkCourier', 'ekart:tiered')
        ->assertSee('On file at Ekart Tiered')
        ->assertSee('Old Godown')
        ->assertDontSee('Another seller');
});

test('staff who can only view shipping cannot register addresses', function () {
    useEkartAccounts();
    fakeEkartApi();
    Artisan::call('permissions:sync');
    $viewer = Admin::factory()->create();
    $viewer->assignRole(Role::findOrCreate('Shipping Viewer', 'admin')->syncPermissions([AdminPermissions::SHIPPING_VIEW]));

    Livewire::actingAs($viewer, 'admin')
        ->test('pages::admin.seller-pickup', ['sellerProfile' => ekartTestSeller()])
        ->assertDontSee('Register on all accounts')
        ->call('register')
        ->assertForbidden();

    Http::assertNothingSent();
});

test('a rejected login shows as a login error on the pickup page, and pressing a button tries once more', function () {
    useEkartAccounts();
    Http::fake([
        EKART_BASE.'/integrations/v2/auth/token/flat-client' => Http::response(['message' => 'Unauthorized'], 401),
        EKART_BASE.'/integrations/v2/auth/token/*' => Http::response(['access_token' => 'tok'], 200),
        EKART_BASE.'/api/v2/addresses' => Http::response([], 200),
    ]);
    $seller = ekartTestSeller();
    $page = Livewire::actingAs(shippingAdmin(), 'admin')->test('pages::admin.seller-pickup', ['sellerProfile' => $seller]);

    $page->call('checkCourier', 'ekart:flat')
        ->assertSee('Ekart Flat: Ekart carrier authentication failed')
        ->assertDontSee('On file at Ekart Flat');

    // Background calls stay paused; a second press logs in again (one more attempt, not a loop)
    expect(fn () => app(CarrierManagerInterface::class)->driver('ekart:flat')->getAccessToken())->toThrow(DomainException::class, 'paused');
    $page->call('checkCourier', 'ekart:flat');
    Http::assertSentCount(2);
});

test('a forward package sends the delivery address in Ekart\'s locationV1 format', function () {
    useEkartAccounts();
    fakeEkartApi();

    $sellerOrder = ekartTestSellerOrder(ekartTestSeller(), 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    app(ShipmentServiceInterface::class)->bookShipment($shipment->id);

    $body = Http::recorded(fn (Request $r) => str_contains($r->url(), '/api/v1/package/create'))->first()[0]->data();
    expect($body['drop_location'])->toMatchArray([
        'name' => 'Buyer',
        'phone' => 9876543210,
        'address' => 'Flat 2',
        'pin' => 226001,
        'city' => 'Lucknow',
        'state' => 'Uttar Pradesh',
        'country' => 'India',
    ])->and($body['drop_location'])->not->toHaveKeys(['address_line1', 'address_line2', 'pincode']);
});

test('packages waiting to be booked export to Ekart\'s bulk order sheet, one file per account', function () {
    useEkartAccounts();
    fakeEkartApi();
    $service = app(ShipmentServiceInterface::class);
    $seller = ekartTestSeller();

    $prepaid = ekartTestSellerOrder($seller, 'Bengaluru', '560038', 'Karnataka');
    OrderItem::create(['seller_order_id' => $prepaid->id, 'title' => 'Wooden Train', 'sku' => 'TRAIN-1', 'upid' => 'KHP0000000001', 'seller_name' => 'Store', 'qty' => 2, 'unit_price' => 12500, 'mrp' => 15000, 'line_total' => 25000, 'hsn_code' => '9503', 'gst_rate' => 12, 'gst_amount' => 2679]);
    $heavy = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');

    $tiered = $service->requestShipmentForSellerOrder($prepaid->id, 400, 10, 10, 5);   // suggested: tiered
    $flat = $service->requestShipmentForSellerOrder($heavy->id, 3000, 20, 20, 10);     // suggested: flat

    $export = app(EkartBulkOrderCsv::class);
    $rows = array_map('str_getcsv', explode("\n", trim($export->build($export->pending('ekart:tiered'))['csv'])));

    expect($rows[0])->toBe(EkartBulkOrderCsv::HEADER)
        ->and($rows)->toHaveCount(2)
        ->and(array_combine($rows[0], $rows[1]))->toMatchArray([
            'Order_id' => $prepaid->order->order_number.'-'.$seller->id,
            'Order_Created_Date' => now()->format('d-m-Y'),
            'Shipping_Address_FirstName' => 'Buyer',
            'Shipping_Address' => 'Flat 2, Bengaluru, Karnataka',
            'Shipping_Address_Phone' => '9876543210',
            'Shipping_Address_Pincode/Zipcode' => '560038',
            'Line_Item_SKU' => 'TRAIN-1',
            'Line_Item_HSN' => '9503',
            'Line_Item_Name' => 'Wooden Train',
            'Line_Item_Retail_Price' => '125',
            'Line_Item_Tax/VAT_Slab' => '12',
            'Line_Item_Quantity' => '2',
            'Payment_Mode' => 'Prepaid',
            'Is_Confirmed' => 'true',
        ])
        ->and($export->pending('ekart:flat')->pluck('id')->all())->toBe([$flat->id]);
    Http::assertNothingSent();

    Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.shipments-index')
        ->assertSee('Download CSV: Ekart Tiered (1)')
        ->assertSee('Download CSV: Ekart Flat (1)')
        ->call('downloadEkartCsv', 'ekart:tiered')
        ->assertFileDownloaded();
});

test('a COD package whose lines do not add up to the amount due is flagged', function () {
    useEkartAccounts();
    $seller = ekartTestSeller();
    $order = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh', cod: true);
    OrderItem::create(['seller_order_id' => $order->id, 'title' => 'Kite', 'sku' => 'KITE', 'upid' => 'KHP0000000002', 'seller_name' => 'Store', 'qty' => 1, 'unit_price' => 30000, 'mrp' => 30000, 'line_total' => 30000, 'hsn_code' => '9503', 'gst_rate' => 18, 'gst_amount' => 4576]);
    app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($order->id, 3000, 20, 20, 10);

    $export = app(EkartBulkOrderCsv::class);
    $warnings = $export->build($export->pending('ekart:flat'))['warnings'];

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('items add up to ₹300 but ₹250 is to be collected');
});

test('a package booked in the Ekart panel is recorded with its AWB and the order is shipped', function () {
    useEkartAccounts();
    fakeEkartApi();
    $sellerOrder = ekartTestSellerOrder(ekartTestSeller(), 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);

    Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.shipments-show', ['shipment' => $shipment->id])
        ->assertSee('Booked in Ekart panel')
        ->assertSee($sellerOrder->order->order_number.'-'.$sellerOrder->seller_profile_id)
        ->set('bookProvider', 'ekart:tiered')
        ->set('manualAwb', ' ek500123456 ')
        ->call('recordManualBooking')
        ->assertSee('Recorded as booked on ekart:tiered (AWB EK500123456)');

    $shipment->refresh();
    expect($shipment->isBooked())->toBeTrue()
        ->and($shipment->awb)->toBe('EK500123456')
        ->and($shipment->provider)->toBe('ekart:tiered')
        ->and($shipment->estimated_carrier_charges_paise)->toBe(28400)
        ->and($sellerOrder->fresh()->status)->toBe(SellerOrderStatus::Shipped)
        ->and($sellerOrder->fresh()->tracking_number)->toBe('EK500123456');
    Http::assertNothingSent();

    // Recorded once; a second order cannot reuse the AWB
    $other = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder(ekartTestSellerOrder(ekartTestSeller(), 'Lucknow', '226001', 'Uttar Pradesh')->id, 500, 10, 10, 5);
    expect(fn () => app(ShipmentServiceInterface::class)->recordManualBooking($shipment->id, 'EK999999'))->toThrow(DomainException::class, 'not waiting')
        ->and(fn () => app(ShipmentServiceInterface::class)->recordManualBooking($other->id, 'EK500123456'))->toThrow(DomainException::class, 'already on another shipment');
});

test('staff who can only view shipping cannot export or record AWBs', function () {
    useEkartAccounts();
    $sellerOrder = ekartTestSellerOrder(ekartTestSeller(), 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    Artisan::call('permissions:sync');
    $viewer = Admin::factory()->create();
    $viewer->assignRole(Role::findOrCreate('Shipping Viewer', 'admin')->syncPermissions([AdminPermissions::SHIPPING_VIEW]));

    Livewire::actingAs($viewer, 'admin')->test('pages::admin.shipments-index')
        ->assertDontSee('Download CSV')
        ->call('downloadEkartCsv', 'ekart:flat')->assertForbidden();
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.shipments-show', ['shipment' => $shipment->id])
        ->set('manualAwb', 'EK123456')->call('recordManualBooking')->assertForbidden();

    expect($shipment->fresh()->awb)->toBeNull();
});

test('addresses typed on several lines become one line in the bulk sheet', function () {
    useEkartAccounts();
    $seller = ekartTestSeller();
    $order = ekartTestSellerOrder($seller, 'Darbhanga', '847115', 'Bihar');
    $order->order->update(['delivery_address' => ['name' => "pradeep\nkumar  karn", 'phone' => '8825137323', 'address_line' => "LAKSHMIPUR\r\nTELHAN\nMURIA", 'locality' => 'Near Postoffice', 'city' => 'Darbhanga', 'state' => 'Bihar', 'pincode' => '847115']]);
    OrderItem::create(['seller_order_id' => $order->id, 'title' => "Night\nLamp", 'sku' => 'L1', 'upid' => 'KHP0000000003', 'seller_name' => 'Store', 'qty' => 1, 'unit_price' => 25000, 'mrp' => 25000, 'line_total' => 25000, 'hsn_code' => '9405', 'gst_rate' => 18, 'gst_amount' => 3814]);
    app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($order->id, 3000, 20, 20, 10);

    $export = app(EkartBulkOrderCsv::class);
    $csv = $export->build($export->pending('ekart:flat'))['csv'];
    $lines = explode("\n", trim($csv));

    expect($lines)->toHaveCount(2);
    $row = array_combine(str_getcsv($lines[0]), str_getcsv($lines[1]));
    expect($row['Shipping_Address'])->toBe('LAKSHMIPUR, TELHAN, MURIA, Near Postoffice, Darbhanga, Bihar')
        ->and($row['Shipping_Address_FirstName'])->toBe('pradeep')
        ->and($row['Shipping_Address_LastName'])->toBe('kumar karn')
        ->and($row['Line_Item_Name'])->toBe('Night Lamp');
});

test('admin staff move a package to another account without booking it', function () {
    useEkartAccounts();
    fakeEkartApi();
    $sellerOrder = ekartTestSellerOrder(ekartTestSeller(), 'Bengaluru', '560038', 'Karnataka');
    $shipment = app(ShipmentServiceInterface::class)->requestShipmentForSellerOrder($sellerOrder->id, 400, 10, 10, 5);
    expect($shipment->provider)->toBe('ekart:tiered');

    Livewire::actingAs(shippingAdmin(), 'admin')
        ->test('pages::admin.shipments-show', ['shipment' => $shipment->id])
        ->set('bookProvider', 'ekart:flat')
        ->call('assignAccount')
        ->assertSee('Moved to ekart:flat');

    expect($shipment->fresh()->provider)->toBe('ekart:flat')
        ->and($shipment->fresh()->estimated_carrier_charges_paise)->toBe(9000)
        ->and($shipment->fresh()->booking_status)->toBe(Shipment::BOOKING_PENDING);
    Http::assertNothingSent();
});

test('cancelling a leftover shipment of a cancelled order cancels it at Ekart and keeps the order cancelled', function () {
    fakeEkartApi();
    $service = app(ShipmentServiceInterface::class);
    $seller = ekartTestSeller(User::factory()->create());
    $sellerOrder = ekartTestSellerOrder($seller, 'Lucknow', '226001', 'Uttar Pradesh');
    $shipment = $service->requestShipmentForSellerOrder($sellerOrder->id, 3000, 20, 20, 10);
    $shipment->forceFill(['provider' => 'ekart', 'awb' => 'EK777', 'booking_status' => Shipment::BOOKING_BOOKED])->save();
    SellerOrder::withoutGlobalScopes()->whereKey($sellerOrder->id)->update(['status' => SellerOrderStatus::Cancelled->value]);

    // Admin sees the warning on the shipment page
    Livewire::actingAs(shippingAdmin(), 'admin')->test('pages::admin.shipments-show', ['shipment' => $shipment->id])
        ->assertSeeHtml('data-test="cancelled-order-active-shipment"');

    $service->cancelShipment($shipment->id, 'admin', 1);

    expect($shipment->fresh()->status->value)->toBe('cancelled')
        ->and(SellerOrder::withoutGlobalScopes()->find($sellerOrder->id)->status->value)->toBe('cancelled');
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/package/cancel?tracking_id=EK777'));
});

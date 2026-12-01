<?php

use App\Models\CustomerOrder;
use App\Models\Rider;
use App\Models\User;
use App\Services\CustomerApiTokenService;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use App\Settlements\Services\AppOrderSettlementService;
use Database\Seeders\FeeScheduleSeeder;
use Illuminate\Support\Facades\Artisan;

// A delivered app order settles each seller for the goods only (sprynt-memory.md, "Customer fees"): item prices less
// the marketplace fees, never the delivery, small-cart or handling fee or the tip.

beforeEach(function () {
    config(['catalog.declarations_required_from' => null]);
    $this->seed(FeeScheduleSeeder::class);

    $this->customer = User::factory()->create(['phone' => '9876511111']);
    $this->customerToken = app(CustomerApiTokenService::class)->issue($this->customer, 'Customer phone')['plain'];
    $this->riderUser = User::factory()->create(['phone' => '9876522222']);
    Rider::create(['user_id' => $this->riderUser->id, 'name' => 'Rahul', 'phone' => '9876522222', 'is_online' => true, 'is_active' => true]);
    $this->riderToken = app(CustomerApiTokenService::class)->issue($this->riderUser, 'Rider phone')['plain'];

    // ₹80 a piece: a ₹160 cart pays delivery and handling on top, and a ₹20 tip
    $this->product = makeSearchableProduct(['selling_price' => 8000, 'mrp' => 9000]);
    $this->seller = $this->product->variants()->first()->listings()->first()->sellerProfile;
    $this->customerApi = fn () => $this->withToken($this->customerToken)->withHeader('X-Store-Id', 'store-1');
    $this->riderApi = fn () => $this->withToken($this->riderToken)->withHeader('X-Store-Id', 'store-1');
});

function deliveredAppOrder($test): CustomerOrder
{
    $variantId = $test->product->variants()->first()->id;
    ($test->customerApi)()->putJson("/api/v1/customer/cart/items/{$variantId}", ['qty' => 2])->assertOk();
    ($test->customerApi)()->putJson('/api/v1/customer/cart/tip', ['tip' => 2000])->assertOk();
    $addressId = ($test->customerApi)()->postJson('/api/v1/customer/addresses', [
        'label' => 'home', 'houseDetails' => '9, Park Road', 'area' => 'Sector 15', 'city' => 'Noida', 'state' => 'Uttar Pradesh',
        'postalCode' => '201301', 'location' => ['lat' => 28.58, 'lng' => 77.31], 'receiverName' => 'Meera', 'receiverPhone' => '9876511111',
    ])->assertCreated()->json('data.id');
    $orderId = ($test->customerApi)()->postJson('/api/v1/customer/orders', [
        'cartVersion' => ($test->customerApi)()->getJson('/api/v1/customer/cart')->json('data.version'), 'addressId' => (string) $addressId, 'paymentMethod' => 'cod',
    ])->assertCreated()->json('data.order.id');

    ($test->riderApi)()->postJson("/api/v1/customer/rider/orders/{$orderId}/accept")->assertOk();
    ($test->riderApi)()->postJson("/api/v1/customer/rider/orders/{$orderId}/status", ['status' => 'picked_up'])->assertOk();
    ($test->riderApi)()->postJson("/api/v1/customer/rider/orders/{$orderId}/status", [
        'status' => 'delivered', 'deliveryOtp' => CustomerOrder::findOrFail($orderId)->delivery_otp,
    ])->assertOk();

    return CustomerOrder::findOrFail($orderId);
}

test('delivery settles the seller for the goods only, held for a day', function () {
    $order = deliveredAppOrder($this);

    $settlement = SellerOrderSettlement::sole();
    $fees = collect($order->bill_snapshot['lines'])->whereIn('code', ['delivery_fee', 'small_cart_fee', 'handling_fee', 'tip'])->sum('amount');
    expect($fees)->toBeGreaterThan(0)
        ->and($settlement->seller_order_id)->toBe(AppOrderSettlementService::settlementKey((string) $order->id, $this->seller->id))
        ->and($settlement->order_id)->toBe((string) $order->id)
        ->and($settlement->seller_profile_id)->toBe($this->seller->id)
        ->and((int) $settlement->gross_amount)->toBe(16000)
        ->and((int) $settlement->net_payout)->toBe(16000 - (int) $settlement->total_deductions)
        ->and((int) $settlement->total_deductions)->toBeGreaterThan(0)
        ->and($settlement->status)->toBe(SettlementStatus::OnHold);

    // The ledger: the sale at the item price, and the fees against it; nothing for delivery, handling or the tip
    $entries = SellerLedgerEntry::where('seller_order_id', $settlement->seller_order_id)->get();
    expect((int) $entries->where('type', LedgerEntryType::Sale)->sum('amount'))->toBe(16000)
        ->and((int) $entries->sum('amount'))->toBe((int) $settlement->net_payout)
        ->and($entries->pluck('type')->map(fn ($t) => $t->value)->all())->not->toContain(LedgerEntryType::DeliveryCharge->value);
});

test('settling again changes nothing, and the hold is released after a day', function () {
    $order = deliveredAppOrder($this);
    app(AppOrderSettlementService::class)->settleDelivered($order);
    expect(SellerOrderSettlement::count())->toBe(1);

    $this->travel(25)->hours();
    Artisan::call('settlements:release');

    expect(SellerOrderSettlement::sole()->status)->toBe(SettlementStatus::Eligible);
});

test('an order that is not delivered is not settled', function () {
    $variantId = $this->product->variants()->first()->id;
    ($this->customerApi)()->putJson("/api/v1/customer/cart/items/{$variantId}", ['qty' => 1])->assertOk();

    expect(app(AppOrderSettlementService::class)->settleDelivered((new CustomerOrder)->forceFill(['status' => 'accepted'])))->toBe([])
        ->and(SellerOrderSettlement::count())->toBe(0);
});

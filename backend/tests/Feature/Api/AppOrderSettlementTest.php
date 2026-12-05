<?php

use App\Models\CustomerOrder;
use App\Models\CustomerOrderInvoice;
use App\Models\Rider;
use App\Models\User;
use App\Orders\Services\AppOrderInvoiceService;
use App\Services\CustomerApiTokenService;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use App\Settlements\Services\AppOrderSettlementService;
use Database\Seeders\FeeScheduleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// A delivered app order settles each seller for the goods only (sprynt-memory.md, "Customer fees"): item prices less
// the marketplace fees, never the delivery, small-cart or handling fee or the tip.

beforeEach(function () {
    config(['catalog.declarations_required_from' => null]);
    $this->seed(FeeScheduleSeeder::class);

    $this->customer = User::factory()->create(['phone' => '9876511111']);
    $this->customerToken = app(CustomerApiTokenService::class)->issue($this->customer, 'Customer phone')['plain'];
    $this->riderUser = User::factory()->create(['phone' => '9876522222']);
    Rider::create(['user_id' => $this->riderUser->id, 'name' => 'Rahul', 'phone' => '9876522222', 'is_online' => true, 'is_active' => true]);
    $this->riderToken = app(CustomerApiTokenService::class)->issue($this->riderUser, 'Rider phone', 'rider')['plain'];

    // ₹80 a piece: a ₹160 cart pays delivery and handling on top, and a ₹20 tip
    $this->product = makeSearchableProduct(['selling_price' => 8000, 'mrp' => 9000]);
    $this->seller = $this->product->variants()->first()->listings()->first()->sellerProfile;
    $this->customerApi = fn () => $this->withToken($this->customerToken)->withHeader('X-Store-Id', $this->product->variants()->firstOrFail()->listings()->firstOrFail()->store_id);
    $this->riderApi = fn () => $this->withToken($this->riderToken)->withHeader('X-Store-Id', $this->product->variants()->firstOrFail()->listings()->firstOrFail()->store_id);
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

    ($test->riderApi)()->postJson("/api/v1/rider/orders/{$orderId}/accept")->assertOk();
    ($test->riderApi)()->postJson("/api/v1/rider/orders/{$orderId}/status", ['status' => 'picked_up'])->assertOk();
    ($test->riderApi)()->postJson("/api/v1/rider/orders/{$orderId}/status", [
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

// GST invoices issued at delivery (App\Orders\Services\AppOrderInvoiceService, config/invoices.php)

test('delivery issues the seller a goods invoice and the platform a fee invoice, without the tip', function () {
    $order = deliveredAppOrder($this);
    $year = AppOrderInvoiceService::financialYear(now());

    $goods = CustomerOrderInvoice::where('kind', 'goods')->sole();
    $fees = CustomerOrderInvoice::where('kind', 'fees')->sole();

    // Goods: the seller (Maharashtra) supplies a customer in Uttar Pradesh, so IGST; ₹160 at 18% includes ₹24.41 GST
    expect($goods->invoice_number)->toBe("SP{$year}-00001")
        ->and($goods->seller_profile_id)->toBe($this->seller->id)
        ->and($goods->supplier['gstin'])->toBe($this->seller->gstin)
        ->and($goods->total)->toBe(16000)
        ->and($goods->taxable_total)->toBe(13559)
        ->and($goods->gst_total)->toBe(2441)
        ->and($goods->inter_state)->toBeTrue()
        ->and($goods->lines[0])->toMatchArray(['qty' => 2, 'code' => '8517', 'rate' => 18.0, 'total' => 16000]);

    // Fees: the platform's own registration (OriginItems), delivery and handling only; the ₹20 tip is the rider's
    $billFees = collect($order->bill_snapshot['lines'])->whereIn('code', ['delivery_fee', 'small_cart_fee', 'handling_fee'])->where('amount', '>', 0)->sum('amount');
    expect($fees->invoice_number)->toBe("SF{$year}-00001")
        ->and($fees->seller_profile_id)->toBeNull()
        ->and($fees->supplier['gstin'])->toBe(config('invoices.platform.gstin'))
        ->and($fees->total)->toBe($billFees)
        ->and(collect($fees->lines)->pluck('code')->all())->toContain('996812')
        ->and(collect($fees->lines)->pluck('description')->all())->not->toContain('Rider tip');
});

test('a seller in the customer\'s state charges CGST and SGST, and numbers follow on per supplier', function () {
    $this->seller->update(['pickup_state' => 'Uttar Pradesh']);
    deliveredAppOrder($this);
    deliveredAppOrder($this);

    $goods = CustomerOrderInvoice::where('kind', 'goods')->orderBy('invoice_number')->get();
    expect($goods)->toHaveCount(2)
        ->and($goods[0]->inter_state)->toBeFalse()
        ->and($goods[1]->invoice_number)->toEndWith('-00002');

    // Issuing again changes nothing
    app(AppOrderInvoiceService::class)->issueForDelivered(CustomerOrder::findOrFail($goods[0]->customer_order_id));
    expect(CustomerOrderInvoice::count())->toBe(4);
});

test('the app lists the invoices with signed links; the page needs the signature', function () {
    $order = deliveredAppOrder($this);

    $list = ($this->customerApi)()->getJson("/api/v1/customer/orders/{$order->id}/invoices")->assertOk()->json('data');
    expect(collect($list)->pluck('kind')->all())->toBe(['fees', 'goods']);

    $goods = collect($list)->firstWhere('kind', 'goods');
    $this->get($goods['url'])->assertOk()->assertSee($goods['number'])->assertSee('IGST');
    $this->get(route('app-invoices.show', ['invoice' => $goods['id']]))->assertForbidden();

    // Someone else's order: not found
    $other = User::factory()->create();
    $this->withToken(app(CustomerApiTokenService::class)->issue($other, 'Other')['plain'])
        ->getJson("/api/v1/customer/orders/{$order->id}/invoices")->assertNotFound();
});

test('an order delivered with no fee schedule is settled later by the catch-up command', function () {
    DB::table('fee_collection_rules')->delete();
    DB::table('fee_closing_slabs')->delete();
    DB::table('fee_commission_slabs')->delete();
    DB::table('fee_shipping_slabs')->delete();
    DB::table('fee_schedules')->delete();

    $order = deliveredAppOrder($this);
    expect($order->status)->toBe('delivered')
        ->and(SellerOrderSettlement::count())->toBe(0);

    $this->seed(FeeScheduleSeeder::class);
    Artisan::call('settlements:settle-app-orders');

    expect(SellerOrderSettlement::sole()->order_id)->toBe((string) $order->id)
        ->and(CustomerOrderInvoice::where('customer_order_id', $order->id)->count())->toBe(2);
});

<?php

use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderCreditNote;
use App\Models\CustomerOrderRefund;
use App\Models\CustomerOrderTransaction;
use App\Models\Rider;
use App\Models\User;
use App\Orders\Services\AppOrderItemRefunds;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use App\Services\CustomerApiTokenService;
use App\Settlements\Contracts\SellerLedgerServiceInterface;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\PayoutStatus;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use App\Settlements\Models\SellerPayout;
use App\Settlements\Models\SellerPayoutBatch;
use App\Settlements\Services\FeeInvoiceService;
use Carbon\CarbonImmutable;
use Database\Seeders\FeeScheduleSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Refunds after delivery for missing, damaged or wrong items (AppOrderItemRefunds): the customer gets back what they
// paid for those units, and the seller pays — the units come off its ledger and it issues a GST credit note.

const REFUND_RZP_SECRET = 'refund_test_secret';

beforeEach(function () {
    config([
        'catalog.declarations_required_from' => null,
        'payments.gateways.razorpay.test.key_id' => 'rzp_test_refunds',
        'payments.gateways.razorpay.test.key_secret' => REFUND_RZP_SECRET,
        'payments.gateways.razorpay.webhook_secret' => 'refund_whsec',
    ]);
    $this->seed(FeeScheduleSeeder::class);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentSetting::create(['cod_enabled' => true, 'online_enabled' => true, 'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30]);

    $this->gatewayRefunds = [];
    Http::fake([
        'api.razorpay.com/v1/orders' => fn (HttpRequest $request) => Http::response(['id' => 'order_RF1', 'amount' => $request['amount'], 'currency' => 'INR']),
        'api.razorpay.com/v1/payments/*/refund' => function (HttpRequest $request) {
            $this->gatewayRefunds[] = (int) $request['amount'];

            return Http::response(['id' => 'rfnd_RF'.count($this->gatewayRefunds), 'amount' => $request['amount'], 'status' => 'processed', 'payment_id' => 'pay_RF1']);
        },
    ]);

    $this->customer = User::factory()->create(['phone' => '9876533333']);
    $this->customerToken = app(CustomerApiTokenService::class)->issue($this->customer, 'Customer phone')['plain'];
    $riderUser = User::factory()->create(['phone' => '9876544444']);
    Rider::create(['user_id' => $riderUser->id, 'name' => 'Ravi', 'phone' => '9876544444', 'is_online' => true, 'is_active' => true]);
    $this->riderToken = app(CustomerApiTokenService::class)->issue($riderUser, 'Rider phone')['plain'];

    // ₹80 a piece, two in the cart
    $this->product = makeSearchableProduct(['selling_price' => 8000, 'mrp' => 9000]);
    $this->seller = $this->product->variants()->first()->listings()->first()->sellerProfile;
    $this->customerApi = fn () => $this->withToken($this->customerToken)->withHeader('X-Store-Id', 'store-1');
    $this->riderApi = fn () => $this->withToken($this->riderToken)->withHeader('X-Store-Id', 'store-1');
    $this->admin = Admin::factory()->superAdmin()->create();
});

/** Two units ordered in the app, paid by COD or online, and delivered by the rider. */
function refundTestDeliveredOrder($test, string $method = 'cod'): CustomerOrder
{
    $variantId = $test->product->variants()->first()->id;
    ($test->customerApi)()->putJson("/api/v1/customer/cart/items/{$variantId}", ['qty' => 2])->assertOk();
    $addressId = ($test->customerApi)()->postJson('/api/v1/customer/addresses', [
        'label' => 'home', 'houseDetails' => '4, Lake View', 'area' => 'Sector 21', 'city' => 'Noida', 'state' => 'Uttar Pradesh',
        'postalCode' => '201301', 'location' => ['lat' => 28.57, 'lng' => 77.32], 'receiverName' => 'Anita', 'receiverPhone' => '9876533333',
    ])->assertCreated()->json('data.id');
    $orderId = ($test->customerApi)()->postJson('/api/v1/customer/orders', [
        'cartVersion' => ($test->customerApi)()->getJson('/api/v1/customer/cart')->json('data.version'), 'addressId' => (string) $addressId, 'paymentMethod' => $method,
    ])->assertCreated()->json('data.order.id');

    if ($method !== 'cod') {
        ($test->customerApi)()->postJson("/api/v1/customer/orders/{$orderId}/payment/verify", [
            'razorpayOrderId' => 'order_RF1', 'razorpayPaymentId' => 'pay_RF1',
            'razorpaySignature' => hash_hmac('sha256', 'order_RF1|pay_RF1', REFUND_RZP_SECRET),
        ])->assertOk();
    }

    ($test->riderApi)()->postJson("/api/v1/customer/rider/orders/{$orderId}/accept")->assertOk();
    ($test->riderApi)()->postJson("/api/v1/customer/rider/orders/{$orderId}/status", ['status' => 'picked_up'])->assertOk();
    ($test->riderApi)()->postJson("/api/v1/customer/rider/orders/{$orderId}/status", [
        'status' => 'delivered', 'deliveryOtp' => CustomerOrder::findOrFail($orderId)->delivery_otp,
    ])->assertOk();

    return CustomerOrder::with('items')->findOrFail($orderId);
}

function refundFromAdmin($test, CustomerOrder $order, int $units, string $reason = 'missing_item')
{
    return Livewire::actingAs($test->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->set('refundUnits.'.$order->items->first()->id, (string) $units)
        ->set('refundReason', $reason)
        ->call('refund');
}

/** The ledger change for refunding $units of the item's entries, as SellerLedgerService scales them. */
function expectedReversal(string $settlementKey, int $unitsBefore, int $units, int $lineQty): int
{
    $scale = fn (int $amount, int $u) => $u >= $lineQty ? $amount : intdiv($amount * $u, $lineQty);

    return -(int) SellerLedgerEntry::where('seller_order_id', $settlementKey)->where('source_key', 'like', 'settlement:%')->get()
        ->sum(fn (SellerLedgerEntry $e) => $scale((int) $e->amount, $unitsBefore + $units) - $scale((int) $e->amount, $unitsBefore));
}

test('a COD order: one missing unit is refunded by hand, comes off the seller and gets a credit note', function () {
    $order = refundTestDeliveredOrder($this);
    $settlement = SellerOrderSettlement::sole();

    refundFromAdmin($this, $order, 1)->assertHasNoErrors()->assertSee('Pay the customer, then mark it paid');

    $refund = CustomerOrderRefund::sole();
    $transaction = CustomerOrderTransaction::where('type', 'refund')->sole();
    expect($refund->amount)->toBe(8000)
        ->and($refund->created_by_admin_id)->toBe($this->admin->id)
        ->and($refund->lines)->toBe([['order_item_id' => $order->items->first()->id, 'seller_profile_id' => $this->seller->id, 'qty' => 1, 'item_value' => 8000, 'refund_amount' => 8000]])
        ->and($transaction->gateway)->toBe('manual')
        ->and($transaction->status)->toBe('pending')
        ->and($this->gatewayRefunds)->toBe([]);

    // The seller: half the line reversed (sale off, fees and taxes back)
    $reversals = SellerLedgerEntry::where('type', LedgerEntryType::Reversal)->get();
    expect((int) $reversals->sum('amount'))->toBe(expectedReversal($settlement->seller_order_id, 0, 1, 2))
        ->and((int) $reversals->where('source_key', "reversal:refund:{$refund->id}:sale:{$order->items->first()->id}")->sole()->amount)->toBe(-8000)
        ->and(app(SellerLedgerServiceInterface::class)->getSellerBalance($this->seller->id)->carriedNegativePaise)->toBe(-(int) $reversals->sum('amount'));

    // The seller's credit note against its goods invoice
    $note = CustomerOrderCreditNote::sole();
    expect($note->credit_note_number)->toStartWith('SPC')->toEndWith('-00001')
        ->and($note->total)->toBe(8000)
        ->and($note->lines[0]['qty'])->toBe(1)
        ->and($note->taxable_total + $note->gst_total)->toBe(8000)
        ->and($note->invoice->kind)->toBe('goods');

    // The customer app shows the refund on its way, then done once the team has paid it
    ($this->customerApi)()->getJson("/api/v1/customer/orders/{$order->id}")
        ->assertJsonPath('data.refund.amount', 8000)->assertJsonPath('data.refund.status', 'processing');

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->call('markRefundPaid', $transaction->id)->assertHasErrors('manualReference.'.$transaction->id)
        ->set('manualReference.'.$transaction->id, 'UPI-4455')
        ->call('markRefundPaid', $transaction->id)->assertHasNoErrors();

    expect($transaction->fresh()->status)->toBe('processed')
        ->and($transaction->fresh()->meta['reference'])->toBe('UPI-4455')
        ->and($order->fresh()->payment_status)->toBe('partially_refunded');
    ($this->customerApi)()->getJson("/api/v1/customer/orders/{$order->id}")->assertJsonPath('data.refund.status', 'done');
});

test('refunding the other unit too reverses the whole line exactly, and nothing more can be refunded', function () {
    $order = refundTestDeliveredOrder($this);
    $settlement = SellerOrderSettlement::sole();

    refundFromAdmin($this, $order, 1)->assertHasNoErrors();
    refundFromAdmin($this, $order, 1, 'damaged_item')->assertHasNoErrors();

    expect((int) SellerLedgerEntry::where('type', LedgerEntryType::Reversal)->sum('amount'))->toBe(-(int) $settlement->net_payout)
        ->and(CustomerOrderCreditNote::orderBy('credit_note_number')->pluck('credit_note_number')->map(fn ($n) => substr($n, -5))->all())->toBe(['00001', '00002']);

    refundFromAdmin($this, $order, 1)->assertSee('Only 0 of');
    expect(CustomerOrderRefund::count())->toBe(2);
});

test('an online order is refunded through Razorpay at once', function () {
    $order = refundTestDeliveredOrder($this, 'upi');

    refundFromAdmin($this, $order, 1, 'damaged_item')->assertHasNoErrors()->assertSee('sent to the customer');

    $transaction = CustomerOrderTransaction::where('type', 'refund')->sole();
    expect($this->gatewayRefunds)->toBe([8000])
        ->and($transaction->gateway)->toBe('razorpay')
        ->and($transaction->status)->toBe('processed')
        ->and($transaction->gateway_refund_id)->toBe('rfnd_RF1')
        ->and($order->fresh()->payment_status)->toBe('partially_refunded');
});

test('the customer gets back what they paid: a coupon\'s share of the units is kept back', function () {
    $order = refundTestDeliveredOrder($this);
    // A ₹20 platform coupon on the ₹160 of items
    $bill = $order->bill_snapshot;
    $bill['lines'][] = ['code' => 'coupon', 'label' => 'Coupon SAVE20', 'amount' => -2000];
    $order->forceFill(['bill_snapshot' => $bill])->save();

    refundFromAdmin($this, $order, 1)->assertHasNoErrors();

    $refund = CustomerOrderRefund::sole();
    expect($refund->amount)->toBe(7000)
        ->and($refund->lines[0]['item_value'])->toBe(8000)
        // The seller was credited the full price, so its credit note and ledger reverse the full price
        ->and(CustomerOrderCreditNote::sole()->total)->toBe(8000)
        ->and((int) SellerLedgerEntry::where('type', LedgerEntryType::Reversal)->where('source_key', 'like', '%:sale:%')->sum('amount'))->toBe(-8000);
});

test('only a delivered order can have items refunded, and only staff with refunds.manage', function () {
    $order = appTestOrder($this->customer, $this->seller, 'packed');
    expect(fn () => app(AppOrderItemRefunds::class)->refund($order, [$order->items->first()->id => 1], 'missing_item', null, null))
        ->toThrow(DomainException::class, 'Only a delivered order');

    $delivered = refundTestDeliveredOrder($this);
    $viewer = Admin::factory()->create();
    Artisan::call('permissions:sync');
    $role = Role::findOrCreate('Orders Viewer', 'admin');
    $role->syncPermissions(['orders.view', 'orders.manage']);
    $viewer->assignRole($role);

    Livewire::actingAs($viewer, 'admin')->test('pages::admin.orders-show', ['order' => $delivered])
        ->set('refundUnits.'.$delivered->items->first()->id, '1')->set('refundReason', 'missing_item')
        ->call('refund')->assertForbidden();
    expect(CustomerOrderRefund::count())->toBe(0);
});

test('the next payout holds the refund back once, not every week', function () {
    $order = refundTestDeliveredOrder($this);
    refundFromAdmin($this, $order, 1)->assertHasNoErrors();
    $ledger = app(SellerLedgerServiceInterface::class);
    $owed = $ledger->getSellerBalance($this->seller->id)->carriedNegativePaise;
    expect($owed)->toBeGreaterThan(0);

    $batch = SellerPayoutBatch::create(['batch_number' => 'BATCH-T1', 'cutoff_date' => now()->toDateString(), 'status' => 'draft', 'total_sellers_count' => 1, 'total_amount' => 1000]);
    $payout = SellerPayout::create([
        'payout_batch_id' => $batch->id, 'seller_profile_id' => $this->seller->id, 'gross_settlement_amount' => 100000,
        'carried_balance_deduction' => $owed, 'net_amount' => 100000 - $owed, 'status' => PayoutStatus::Paid,
        'bank_account_holder' => 'A', 'bank_account_number_masked' => 'XXXX1234', 'bank_ifsc' => 'HDFC0001234', 'bank_fingerprint' => 'fp-test',
    ]);
    expect($ledger->getSellerBalance($this->seller->id)->carriedNegativePaise)->toBe(0);

    // A failed payout held nothing back
    $payout->update(['status' => PayoutStatus::Failed]);
    expect($ledger->getSellerBalance($this->seller->id)->carriedNegativePaise)->toBe($owed);
});

test('the month\'s fee invoice to the seller nets the fees given back on refunded units', function () {
    $order = refundTestDeliveredOrder($this);
    $commission = -(int) SellerLedgerEntry::where('type', LedgerEntryType::Commission)->sum('amount');
    refundFromAdmin($this, $order, 2)->assertHasNoErrors();

    $result = collect(app(FeeInvoiceService::class)->issueForMonth(CarbonImmutable::now(), false))->firstWhere('seller_profile_id', $this->seller->id);
    expect($commission)->toBeGreaterThan(0)
        ->and($result === null || $result['taxable'] === 0)->toBeTrue();
});

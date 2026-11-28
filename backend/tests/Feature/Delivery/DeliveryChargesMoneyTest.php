<?php

use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Exports\Support\GstLines;
use App\Orders\Models\CreditNote;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\CreditNoteService;
use App\Orders\Services\OrderService;
use App\Orders\Services\SellerOrderFulfillmentService;
use App\Orders\Services\SellerOrderShippingDetailsLookupService;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use App\Settlements\Services\SellerLedgerService;
use Carbon\CarbonImmutable;

// docs/prompts/delivery-charges.md (D2): the delivery charge in COD, refunds, the invoice, credit notes and payouts

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Kolkata'));
});

/**
 * An invoiced package from Haryana to Bihar: 2 lamps at ₹165 (12% GST) and a ₹300 toy (18% GST), plus ₹99 delivery.
 *
 * @return array{sellerOrder: SellerOrder, lamps: OrderItem, toy: OrderItem, seller: User}
 */
function deliveryPackage(PaymentMethod $method = PaymentMethod::Online, SellerOrderStatus $status = SellerOrderStatus::Delivered): array
{
    $seller = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $seller->id, 'legal_name' => 'Gift Ki Dukan', 'pickup_state' => 'Haryana']);
    $seller = $seller->fresh();

    $order = Order::create([
        'order_number' => 'KH-'.fake()->unique()->numerify('#####'),
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => 'intent-'.fake()->unique()->uuid(),
        'status' => OrderStatus::Placed,
        'delivery_address' => ['name' => 'Ravi K', 'phone' => '9876543210', 'address_line' => 'Flat 2', 'city' => 'Patna', 'pincode' => '800001'],
        'delivery_state' => 'Bihar',
        'payment_method' => $method,
        'payment_status' => $method === PaymentMethod::Online ? PaymentStatus::Completed : PaymentStatus::Pending,
        'items_mrp_total' => 63000, 'discount_total' => 0,
        'delivery_fee' => 9900,
        'grand_total' => 63000 + 9900,
        'placed_at' => now()->subDays(3),
    ]);
    $so = SellerOrder::create([
        'order_id' => $order->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'seller_store_name' => 'Gift Ki Dukan',
        'seller_gstin' => '06ABCDE1234F1Z5',
        'seller_pickup_state' => 'Haryana',
        'status' => $status,
        'invoice_number' => 'S'.$seller->sellerProfile->id.'/2627/00001',
        'invoice_date' => '2026-11-22',
        'subtotal' => 63000, 'discount_total' => 0,
        'grand_total' => 63000,
        'delivery_fee' => 9900,
        'placed_at' => now()->subDays(3),
    ]);
    $lamps = OrderItem::create(['seller_order_id' => $so->id, 'title' => 'Night lamp', 'sku' => 'LAMP', 'upid' => 'KHP0000000001', 'seller_name' => 'Gift Ki Dukan', 'unit_price' => 16500, 'mrp' => 80000, 'qty' => 2, 'line_total' => 33000, 'hsn_code' => '9405', 'gst_rate' => 12, 'gst_amount' => 3536]);
    $toy = OrderItem::create(['seller_order_id' => $so->id, 'title' => 'Toy car', 'sku' => 'CAR', 'upid' => 'KHP0000000002', 'seller_name' => 'Gift Ki Dukan', 'unit_price' => 30000, 'mrp' => 40000, 'qty' => 1, 'line_total' => 30000, 'hsn_code' => '9503', 'gst_rate' => 18, 'gst_amount' => 4576]);

    return ['sellerOrder' => $so->fresh(), 'lamps' => $lamps, 'toy' => $toy, 'seller' => $seller];
}

/** The package's main settlement with its delivery credit, as createSettlementForSellerOrder() records it. */
function deliverySettlement(SellerOrder $so, SettlementStatus $status = SettlementStatus::OnHold): SellerOrderSettlement
{
    $settlement = SellerOrderSettlement::create([
        'seller_order_id' => $so->id, 'order_id' => $so->order_id, 'seller_profile_id' => $so->seller_profile_id,
        'gross_amount' => 0, 'total_deductions' => 0, 'net_payout' => 0, 'claimable_credits' => 0, 'status' => $status, 'return_window_days' => 7,
    ]);
    app(SellerLedgerService::class)->recordDeliveryEntries($settlement, 9900, 18.0, 0.5, 0.1);

    return $settlement;
}

function deliveryRefund(SellerOrder $so, array $units, bool $withDelivery, string $source = 'return_request'): CustomerRefund
{
    $dto = app(CustomerRefundServiceInterface::class)->createRefund($source, fake()->unique()->uuid(), (string) $so->id, $units, true, withDelivery: $withDelivery);

    return CustomerRefund::findOrFail($dto->id);
}

test('the package is taxed for delivery like its principal item and shows it on the invoice', function () {
    ['sellerOrder' => $so, 'seller' => $seller] = deliveryPackage();

    expect($so->customerTotalPaise())->toBe(72900)
        ->and($so->deliveryTax())->toBe(['rate' => 18.0, 'hsn' => '9503'])
        ->and($so->deliveryGstPaise())->toBe(1510); // ₹99 − ₹99 / 1.18

    $this->actingAs($seller)->get(route('seller.orders.invoice', $so->id))->assertOk()
        ->assertSee('data-test="invoice-delivery"', false)->assertSee('Delivery charges')
        ->assertSeeInOrder(['Invoice total', '₹729.00']);
});

test('cash on delivery collects the items and the delivery charge', function () {
    ['sellerOrder' => $so] = deliveryPackage(PaymentMethod::CashOnDelivery, SellerOrderStatus::Packed);

    $details = app(SellerOrderShippingDetailsLookupService::class)->getShippingDetails((string) $so->id);
    expect($details->codAmountPaise)->toBe(72900)->and($details->grandTotalPaise)->toBe(72900);
});

test('a partial COD delivery collects the delivered items and the delivery charge', function () {
    ['sellerOrder' => $so, 'lamps' => $lamps, 'toy' => $toy] = deliveryPackage(PaymentMethod::CashOnDelivery, SellerOrderStatus::Shipped);

    app(SellerOrderFulfillmentService::class)->confirmPartialDelivery((string) $so->id, [$lamps->id], [$toy->id]);

    expect($so->fresh()->expected_cod_amount_paise)->toBe(33000 + 9900);
});

test('delivery goes back only with the package\'s last units, once, when asked', function () {
    ['sellerOrder' => $so, 'lamps' => $lamps, 'toy' => $toy] = deliveryPackage();

    // Not the last units: no delivery
    $first = deliveryRefund($so, [$lamps->id => 2], withDelivery: true);
    expect($first->delivery_fee_paise)->toBe(0)->and($first->amount_paise)->toBe(33000);

    // The last unit, the customer not at fault: delivery too, and credited on the credit note
    $last = deliveryRefund($so, [$toy->id => 1], withDelivery: true);
    expect($last->delivery_fee_paise)->toBe(9900)->and($last->amount_paise)->toBe(30000 + 9900);

    $note = CreditNote::where('source_id', $last->id)->with('items')->sole();
    $line = $note->items->firstWhere('order_item_id', null);
    expect($line->total_paise)->toBe(9900)->and($line->gst_paise)->toBe(1510)->and((float) $line->gst_rate)->toBe(18.0)
        ->and($note->total_paise)->toBe(39900)
        ->and(app(CreditNoteService::class)->deliveryCredited((string) $so->id))->toBeTrue();
});

test('a change-of-mind return keeps the delivery charge', function () {
    ['sellerOrder' => $so, 'lamps' => $lamps, 'toy' => $toy] = deliveryPackage();

    $refund = deliveryRefund($so, [$lamps->id => 2, $toy->id => 1], withDelivery: false);

    expect($refund->delivery_fee_paise)->toBe(0)->and($refund->amount_paise)->toBe(63000)
        ->and(app(CreditNoteService::class)->deliveryCredited((string) $so->id))->toBeFalse();
});

test('the seller is credited the delivery charge less TCS and TDS, and loses it when it is refunded', function () {
    ['sellerOrder' => $so, 'lamps' => $lamps, 'toy' => $toy] = deliveryPackage();
    deliverySettlement($so);

    $entries = SellerLedgerEntry::where('seller_order_id', $so->id)->get();
    expect($entries->firstWhere('type', LedgerEntryType::DeliveryCharge)->amount)->toBe(9900)
        ->and($entries->where('type', LedgerEntryType::Tcs)->sum('amount'))->toBe(-42) // 0.5% of ₹83.90
        ->and($entries->where('type', LedgerEntryType::Tds)->sum('amount'))->toBe(-8); // 0.1% of ₹83.90, the value without GST

    deliveryRefund($so, [$lamps->id => 2, $toy->id => 1], withDelivery: true);

    $debit = SellerOrderSettlement::where('seller_order_id', $so->id)->where('reference_id', 'like', 'delivery:%')->sole();
    expect($debit->net_payout)->toBe(-(9900 - 42 - 8))->and($debit->status)->toBe(SettlementStatus::Eligible)
        ->and(SellerLedgerEntry::where('seller_order_id', $so->id)->where('source_key', 'like', '%delivery%')->sum('amount'))->toBe(0);
});

test('cancelling a paid package gives the delivery charge back; the void settlement reverses the seller\'s credit once', function () {
    ['sellerOrder' => $so] = deliveryPackage(status: SellerOrderStatus::Packed);
    deliverySettlement($so, SettlementStatus::Pending);

    app(OrderService::class)->cancelSellerOrder($so->fresh(), 'admin', 1, 'Out of stock');

    $refund = CustomerRefund::where('seller_order_id', $so->id)->sole();
    expect($refund->delivery_fee_paise)->toBe(9900)->and($refund->amount_paise)->toBe(72900)
        // No separate debit: the cancelled package's settlement is voided, which reverses everything once
        ->and(SellerOrderSettlement::where('seller_order_id', $so->id)->where('reference_id', 'like', 'delivery:%')->exists())->toBeFalse();
});

test('the GST reports count the delivery charge', function () {
    ['sellerOrder' => $so, 'seller' => $seller] = deliveryPackage();

    $lines = app(GstLines::class)->between(
        ExportScope::forSeller($seller->sellerProfile->id),
        new ExportFilters(from: CarbonImmutable::parse('2026-11-01'), to: CarbonImmutable::parse('2026-11-30')),
    )->all();

    $delivery = collect($lines)->firstWhere('title', 'Delivery charges');
    expect($delivery->taxable)->toBe(8390)->and($delivery->gst)->toBe(1510)->and($delivery->interState)->toBeTrue()->and($delivery->hsn)->toBe('9503');
});

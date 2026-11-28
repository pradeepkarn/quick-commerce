<?php

use App\Exports\Enums\ExportStatus;
use App\Models\User;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\RefundStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Returns\Enums\CourierClaimStatus;
use App\Returns\Enums\CourierClaimType;
use App\Returns\Enums\ReturnReason;
use App\Returns\Enums\ReturnRequestStatus;
use App\Returns\Enums\RtoAdminDecision;
use App\Returns\Enums\RtoConditionStatus;
use App\Returns\Models\CourierClaim;
use App\Returns\Models\ReturnRequest;
use App\Returns\Models\ReturnRequestItem;
use App\Returns\Models\RtoIntakeReport;
use App\Returns\Models\UndeliveredItem;
use App\Shipping\Enums\ShipmentDirection;
use App\Shipping\Models\Shipment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'Asia/Kolkata'));
});

/**
 * A seller order placed at the given IST time with one item (SKU "RINGS-RED", 2 × ₹450 against MRP ₹599).
 *
 * @return array{sellerOrder: SellerOrder, item: OrderItem}
 */
function exportOrder(User $seller, string $number, string $placedAtIst, array $sellerOrder = []): array
{
    $placedAt = CarbonImmutable::parse($placedAtIst, 'Asia/Kolkata')->utc();
    $order = Order::create([
        'order_number' => $number,
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => 'intent-'.$number,
        'status' => OrderStatus::Placed,
        'delivery_address' => ['name' => 'Asha Verma', 'phone' => '9876543210', 'address_line' => '14 Lake View Road', 'city' => 'Pune', 'pincode' => '411001'],
        'delivery_state' => 'Maharashtra',
        'payment_method' => PaymentMethod::CashOnDelivery,
        'payment_status' => PaymentStatus::Pending,
        'items_mrp_total' => 119800,
        'discount_total' => 29800,
        'delivery_fee' => 0,
        'grand_total' => 90000,
        'placed_at' => $placedAt,
    ]);
    $so = SellerOrder::create([
        'order_id' => $order->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'seller_store_name' => 'Asha Toys',
        'status' => SellerOrderStatus::Shipped,
        'invoice_number' => 'AT/2627/0001',
        'invoice_date' => $placedAt->toDateString(),
        'subtotal' => 90000,
        'discount_total' => 0,
        'grand_total' => 90000,
        'placed_at' => $placedAt,
        'shipped_at' => $placedAt->addDay(),
        ...$sellerOrder,
    ]);
    $item = OrderItem::create([
        'seller_order_id' => $so->id,
        'title' => 'Rainbow Stacking Rings',
        'variant_title' => 'Red',
        'sku' => 'RINGS-RED',
        'upid' => 'KHP0000000001',
        'seller_name' => 'Asha Toys',
        'unit_price' => 45000,
        'mrp' => 59900,
        'qty' => 2,
        'line_total' => 90000,
        'coupon_discount_amount' => 5000,
        'coupon_funded_by' => 'platform',
        'hsn_code' => '9503',
        'gst_rate' => 18,
        'gst_amount' => 13729,
    ]);

    return ['sellerOrder' => $so, 'item' => $item];
}

function exportShipment(SellerOrder $sellerOrder, string $awb, ShipmentDirection $direction = ShipmentDirection::Forward): Shipment
{
    return Shipment::create([
        'seller_order_id' => $sellerOrder->id,
        'order_id' => $sellerOrder->order_id,
        'seller_profile_id' => $sellerOrder->seller_profile_id,
        'provider' => 'ekart',
        'awb' => $awb,
        'status' => 'in_transit',
        'direction' => $direction,
        'actual_weight_grams' => 500,
        'volumetric_weight_grams' => 400,
        'chargeable_weight_grams' => 500,
        'length_cm' => 20,
        'width_cm' => 15,
        'height_cm' => 10,
    ]);
}

test('the orders report has one row per item with GST, payment type, ship-to area and AWB, and no buyer contact', function () {
    $seller = exportingSeller();
    ['sellerOrder' => $so] = exportOrder($seller, 'KH-8001', '2026-10-12 20:15');
    exportShipment($so, 'EK123456789');
    exportOrder($seller, 'KH-8002', '2026-10-13 09:00', ['status' => SellerOrderStatus::Cancelled, 'cancelled_by_type' => 'customer', 'cancellation_reason' => 'Ordered by mistake']);
    // Awaiting online payment: sellers never see these
    exportOrder($seller, 'KH-8003', '2026-10-14 09:00', ['status' => SellerOrderStatus::PendingPayment]);
    // Another seller's order
    exportOrder(exportingSeller(), 'KH-8004', '2026-10-14 09:00');

    ['export' => $export, 'rows' => $rows] = exportFor($seller, 'orders', '2026-10-01', '2026-10-31');

    expect($export->status)->toBe(ExportStatus::Ready)
        ->and(array_column($rows, 'Order number'))->toBe(['KH-8001', 'KH-8002'])
        ->and($rows[0])->toMatchArray([
            'Order date' => '2026-10-12 20:15',
            'Status' => 'Shipped',
            'Invoice number' => 'AT/2627/0001',
            'SKU' => 'RINGS-RED',
            'Product' => 'Rainbow Stacking Rings',
            'Variant' => 'Red',
            'Qty' => '2',
            'MRP' => '599.00',
            'Unit price' => '450.00',
            'Line total' => '900.00',
            'Coupon discount' => '50.00',
            'Coupon funded by' => 'Platform',
            'HSN' => '9503',
            'GST rate' => '18',
            'GST amount' => '137.29',
            'Payment type' => 'COD',
            'Ship to city' => 'Pune',
            'Ship to state' => 'Maharashtra',
            'Ship to pincode' => '411001',
            'Courier' => 'Ekart',
            'AWB' => 'EK123456789',
        ])
        ->and($rows[1])->toMatchArray(['Cancellation reason' => 'Ordered by mistake', 'Cancelled by' => 'Customer']);

    $contents = Storage::disk('local')->get($export->file_path);
    expect($contents)->not->toContain('Asha Verma')->not->toContain('9876543210')->not->toContain('Lake View');

    $active = exportFor($seller, 'orders', '2026-10-01', '2026-10-31', ['exclude_cancelled' => true])['rows'];
    expect(array_column($active, 'Order number'))->toBe(['KH-8001']);
});

test('the returns report has one row per returned item with the refund, and only the seller\'s returns', function () {
    $seller = exportingSeller();
    ['sellerOrder' => $so, 'item' => $item] = exportOrder($seller, 'KH-9001', '2026-10-02 10:00');
    $refund = CustomerRefund::create([
        'order_id' => $so->order_id,
        'seller_order_id' => $so->id,
        'user_id' => $so->order->user_id,
        'source_type' => 'return_request',
        'source_id' => 'rr-1',
        'amount_paise' => 45000,
        'status' => RefundStatus::Paid,
        'paid_at' => CarbonImmutable::parse('2026-10-20 12:00', 'Asia/Kolkata')->utc(),
    ]);
    $request = ReturnRequest::create([
        'order_id' => $so->order_id,
        'seller_order_id' => $so->id,
        'user_id' => $so->order->user_id,
        'reason' => ReturnReason::cases()[0],
        'preference' => 'refund',
        'status' => ReturnRequestStatus::cases()[0],
        'customer_notes' => 'The paint smells odd, please call 9876543210',
        'seller_condition' => 'damaged',
        'qc_result' => 'passed',
        'qc_outcome' => 'refund',
        'qc_fault' => 'seller_fault',
        'refund_id' => $refund->id,
    ]);
    $request->forceFill(['created_at' => CarbonImmutable::parse('2026-10-15 11:00', 'Asia/Kolkata')->utc()])->saveQuietly();
    ReturnRequestItem::create(['return_request_id' => $request->id, 'order_item_id' => $item->id, 'units' => 1, 'line_qty' => 2]);

    // Another seller's return in the same month
    ['sellerOrder' => $otherSo, 'item' => $otherItem] = exportOrder(exportingSeller(), 'KH-9002', '2026-10-02 10:00');
    $other = ReturnRequest::create(['order_id' => $otherSo->order_id, 'seller_order_id' => $otherSo->id, 'user_id' => $otherSo->order->user_id, 'reason' => ReturnReason::cases()[0], 'preference' => 'replacement', 'status' => ReturnRequestStatus::cases()[0]]);
    ReturnRequestItem::create(['return_request_id' => $other->id, 'order_item_id' => $otherItem->id, 'units' => 1, 'line_qty' => 2]);

    ['export' => $export, 'rows' => $rows] = exportFor($seller, 'returns', '2026-10-01', '2026-10-31');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'Return ID' => $request->id,
            'Order number' => 'KH-9001',
            'Requested on' => '2026-10-15 11:00',
            'Reason' => ReturnReason::cases()[0]->label(),
            'Customer wants' => 'Refund',
            'SKU' => 'RINGS-RED',
            'Units' => '1',
            'Your condition report' => RtoConditionStatus::Damaged->label(),
            'QC result' => 'Passed',
            'QC outcome' => 'Refund',
            'Fault' => 'Seller fault',
            'Refund amount (whole return)' => '450.00',
            'Refund status' => RefundStatus::Paid->label(),
            'Refunded on' => '2026-10-20 12:00',
        ])
        ->and(Storage::disk('local')->get($export->file_path))->not->toContain('paint smells');
});

test('the RTO report lists returned shipments and undelivered items with their courier claims', function () {
    $seller = exportingSeller();
    ['sellerOrder' => $so, 'item' => $item] = exportOrder($seller, 'KH-9101', '2026-10-01 10:00');
    $shipment = exportShipment($so, 'EK555');

    $report = RtoIntakeReport::create([
        'seller_order_id' => $so->id,
        'shipment_id' => $shipment->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'condition_status' => RtoConditionStatus::Damaged,
        'reported_at' => CarbonImmutable::parse('2026-10-09 15:00', 'Asia/Kolkata')->utc(),
        'admin_decision' => RtoAdminDecision::cases()[0],
    ]);
    CourierClaim::create([
        'claim_number' => 'CLM-1',
        'shipment_id' => $shipment->id,
        'seller_order_id' => $so->id,
        'carrier_name' => 'Ekart',
        'claim_type' => CourierClaimType::cases()[0],
        'claim_amount_paise' => 30000,
        'bearer' => 'courier',
        'status' => CourierClaimStatus::cases()[0],
    ]);

    ['sellerOrder' => $so2, 'item' => $item2] = exportOrder($seller, 'KH-9102', '2026-10-01 10:00');
    $shipment2 = exportShipment($so2, 'EK777');
    $undelivered = UndeliveredItem::create([
        'seller_order_id' => $so2->id,
        'shipment_id' => $shipment2->id,
        'order_item_id' => $item2->id,
        'units' => 1,
        'line_qty' => 2,
        'status' => 'pending',
    ]);
    $undelivered->forceFill(['created_at' => CarbonImmutable::parse('2026-10-10 09:00', 'Asia/Kolkata')->utc()])->saveQuietly();

    $rows = exportFor($seller, 'rto', '2026-10-01', '2026-10-31')['rows'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray([
            'Type' => 'RTO',
            'Date' => '2026-10-09 15:00',
            'Order number' => 'KH-9101',
            'Courier' => 'Ekart',
            'AWB' => 'EK555',
            'Your condition report' => RtoConditionStatus::Damaged->label(),
            'Status' => RtoAdminDecision::cases()[0]->label(),
            'Claim number' => 'CLM-1',
            'Claim amount' => '300.00',
            'Borne by' => 'Courier',
        ])
        ->and($rows[1])->toMatchArray([
            'Type' => 'Undelivered (partial delivery)',
            'Order number' => 'KH-9102',
            'AWB' => 'EK777',
            'SKU' => 'RINGS-RED',
            'Units' => '1',
            'Status' => 'Pending',
            'Claim number' => '',
        ]);

    // Nothing for another seller
    expect(exportFor(exportingSeller(), 'rto', '2026-10-01', '2026-10-31')['rows'])->toBe([]);
});

test('the Orders and Payments pages link to the matching report', function () {
    $seller = exportingSeller();

    Livewire::actingAs($seller)->test('pages::seller.orders-index')
        ->assertSeeHtml(route('seller.reports.index', ['report' => 'orders']))
        ->set('status', 'returns')
        ->assertSeeHtml(route('seller.reports.index', ['report' => 'returns']));

    Livewire::actingAs($seller)->test('pages::seller.payments-index')
        ->assertSeeHtml(route('seller.reports.index', ['report' => 'settlements']));

    $this->actingAs($seller)->get(route('seller.reports.index', ['report' => 'rto']))->assertOk();
    Livewire::withQueryParams(['report' => 'rto'])->actingAs($seller)->test('pages::seller.reports-index')->assertSet('report', 'rto');
});

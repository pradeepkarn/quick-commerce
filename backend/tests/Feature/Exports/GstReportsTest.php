<?php

use App\Models\User;
use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Models\SellerLedgerEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'Asia/Kolkata'));
});

/**
 * An invoiced seller order (seller in Maharashtra) with one line.
 *
 * @return array{sellerOrder: SellerOrder, item: OrderItem}
 */
function gstOrder(User $seller, string $invoiceDate, string $deliveryState, array $item): array
{
    $order = Order::create([
        'order_number' => 'KH-'.Str::upper(Str::random(8)),
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => (string) Str::uuid(),
        'status' => OrderStatus::Placed,
        'delivery_address' => ['name' => 'Asha Verma', 'city' => 'Pune', 'pincode' => '411001'],
        'delivery_state' => $deliveryState,
        'payment_method' => PaymentMethod::Online,
        'payment_status' => PaymentStatus::Completed,
        'items_mrp_total' => $item['line_total'],
        'discount_total' => 0,
        'delivery_fee' => 0,
        'grand_total' => $item['line_total'],
        'placed_at' => now(),
    ]);
    $sellerOrder = SellerOrder::create([
        'order_id' => $order->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'seller_store_name' => 'Asha Toys',
        'seller_gstin' => '27ABCDE1234F1Z5',
        'seller_pickup_state' => 'Maharashtra',
        'status' => SellerOrderStatus::Shipped,
        'invoice_number' => 'S'.$seller->sellerProfile->id.'/2627/'.Str::random(5),
        'invoice_date' => $invoiceDate,
        'subtotal' => $item['line_total'],
        'discount_total' => 0,
        'grand_total' => $item['line_total'],
        'placed_at' => now(),
    ]);
    $line = OrderItem::create([
        'seller_order_id' => $sellerOrder->id,
        'title' => 'Rainbow Stacking Rings',
        'sku' => 'RINGS-'.Str::random(4),
        'upid' => 'KHP0000000001',
        'seller_name' => 'Asha Toys',
        'unit_price' => intdiv($item['line_total'], $item['qty']),
        'mrp' => $item['line_total'],
        ...$item,
    ]);

    return ['sellerOrder' => $sellerOrder, 'item' => $line];
}

/**
 * October: a Maharashtra sale (3 × ₹333.33 at 18%) with one unit credited on 25 Oct, and a Karnataka sale (₹500 at
 * 12%). November and another seller's sale must not appear.
 */
function octoberSales(User $seller): void
{
    ['sellerOrder' => $local, 'item' => $localItem] = gstOrder($seller, '2026-10-05', 'Maharashtra', ['qty' => 3, 'line_total' => 99999, 'hsn_code' => '9503', 'gst_rate' => 18, 'gst_amount' => 15254]);
    gstOrder($seller, '2026-10-20', 'Karnataka', ['qty' => 1, 'line_total' => 50000, 'hsn_code' => '9504', 'gst_rate' => 12, 'gst_amount' => 5357]);
    gstOrder($seller, '2026-11-02', 'Maharashtra', ['qty' => 1, 'line_total' => 10000, 'hsn_code' => '9503', 'gst_rate' => 18, 'gst_amount' => 1525]);
    gstOrder(exportingSeller(), '2026-10-10', 'Maharashtra', ['qty' => 1, 'line_total' => 10000, 'hsn_code' => '9503', 'gst_rate' => 18, 'gst_amount' => 1525]);

    test()->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Asia/Kolkata'));
    app(CustomerRefundServiceInterface::class)->createRefund('return_request', 'rr-oct', (string) $local->id, [$localItem->id => 1], true);
    test()->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'Asia/Kolkata'));
}

test('GST sales nets credit notes against invoices by month, place of supply and rate', function () {
    $seller = exportingSeller();
    octoberSales($seller);

    $rows = collect(exportFor($seller, 'gst_sales', '2026-10-01', '2026-10-31')['rows'])->keyBy('Place of supply');

    expect($rows)->toHaveCount(2)
        ->and($rows['Maharashtra'])->toMatchArray([
            'Month' => '2026-10',
            'State code' => '27',
            'Supply type' => 'Intra-state',
            'GST rate' => '18',
            'Invoices' => '1',
            'Invoice taxable value' => '847.45',
            'Credit notes' => '1',
            'Credit note taxable value' => '282.49',
            'Net taxable value' => '564.96',
            'Net CGST' => '50.85',
            'Net SGST' => '50.85',
            'Net IGST' => '0.00',
            'Net total tax' => '101.70',
            'Net value including tax' => '666.66',
        ])
        ->and($rows['Karnataka'])->toMatchArray([
            'State code' => '29',
            'Supply type' => 'Inter-state',
            'GST rate' => '12',
            'Net taxable value' => '446.43',
            'Net CGST' => '0.00',
            'Net IGST' => '53.57',
            'Net value including tax' => '500.00',
        ]);
});

test('the HSN summary gives net quantity and values per HSN and rate', function () {
    $seller = exportingSeller();
    octoberSales($seller);

    $rows = collect(exportFor($seller, 'gst_hsn', '2026-10-01', '2026-10-31')['rows'])->keyBy('HSN');

    // PHP turns numeric HSN keys into integers
    expect($rows->keys()->all())->toBe([9503, 9504])
        ->and($rows['9503'])->toMatchArray([
            'Month' => '2026-10',
            'Description' => 'Rainbow Stacking Rings',
            'UQC' => 'NOS',
            'GST rate' => '18',
            'Net quantity' => '2',
            'Net taxable value' => '564.96',
            'Net CGST' => '50.85',
            'Net SGST' => '50.85',
            'Net total value' => '666.66',
        ])
        ->and($rows['9504'])->toMatchArray(['Net quantity' => '1', 'Net IGST' => '53.57']);
});

test('the TCS report works out TCS due on net sales and compares it with the ledger', function () {
    config(['exports.operator_gstin' => '27AAAAA0000A1Z5']);
    $seller = exportingSeller();
    octoberSales($seller);

    $october = CarbonImmutable::parse('2026-10-15 12:00', 'Asia/Kolkata')->utc();
    foreach ([
        [LedgerEntryType::Tcs, -600, 'settlement:so-1:tcs:1'],
        [LedgerEntryType::Reversal, 95, 'reversal:settlement:so-1:tcs:1'],
        [LedgerEntryType::Tds, -129, 'settlement:so-1:tds:1'],
        [LedgerEntryType::Commission, -5000, 'settlement:so-1:commission:1'],
    ] as [$type, $amount, $key]) {
        SellerLedgerEntry::create(['seller_profile_id' => $seller->sellerProfile->id, 'type' => $type, 'amount' => $amount, 'description' => 'x', 'source_key' => $key, 'created_at' => $october]);
    }

    $rows = exportFor($seller, 'tcs', '2026-10-01', '2026-10-31')['rows'];

    // Intra-state net ₹564.96 × 0.25% = ₹1.41 CGST and SGST; inter-state ₹446.43 × 0.5% = ₹2.23 IGST
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray([
        'Month' => '2026-10',
        'Taxable supplies' => '1293.88',
        'Returns (credit notes)' => '282.49',
        'Net taxable supplies' => '1011.39',
        'Intra-state net' => '564.96',
        'Inter-state net' => '446.43',
        'CGST TCS' => '1.41',
        'SGST TCS' => '1.41',
        'IGST TCS' => '2.23',
        'TCS due' => '5.05',
        'TCS deducted in ledger' => '5.05',
        'Difference' => '0.00',
        '194-O TDS deducted' => '1.29',
        'Operator GSTIN' => '27AAAAA0000A1Z5',
    ]);
});

test('the reports page offers the GST reports', function () {
    $seller = exportingSeller();

    $this->actingAs($seller)->get(route('seller.reports.index'))
        ->assertOk()
        ->assertSee('GST sales')
        ->assertSee('HSN summary')
        ->assertSee('TCS');
});

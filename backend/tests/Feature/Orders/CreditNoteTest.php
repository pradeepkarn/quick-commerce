<?php

use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\Enums\CreditNoteReason;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\CreditNote;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Orders\Services\SellerOrderFulfillmentService;
use App\Support\CustomerAddressRules;
use App\Support\GstStateCodes;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'Asia/Kolkata'));
});

function creditSeller(): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $user->id, 'legal_name' => 'Asha Toys LLP', 'pickup_state' => 'Maharashtra']);

    return $user->fresh();
}

/**
 * An invoiced, shipped seller order with one line: 3 units at ₹333.33 (line ₹999.99, GST 18% inside it).
 *
 * @return array{sellerOrder: SellerOrder, item: OrderItem}
 */
function invoicedOrder(User $seller, array $sellerOrder = [], array $order = [], array $item = []): array
{
    $o = Order::create([
        'order_number' => 'KH-'.fake()->unique()->numerify('#####'),
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => 'intent-'.fake()->unique()->uuid(),
        'status' => OrderStatus::Placed,
        'delivery_address' => ['name' => 'Asha Verma', 'phone' => '9876543210', 'address_line' => '14 Lake View Road', 'city' => 'Pune', 'pincode' => '411001'],
        'delivery_state' => 'Maharashtra',
        'payment_method' => PaymentMethod::Online,
        'payment_status' => PaymentStatus::Completed,
        'items_mrp_total' => 99999,
        'discount_total' => 0,
        'delivery_fee' => 0,
        'grand_total' => 99999,
        'placed_at' => now()->subDays(3),
        ...$order,
    ]);
    $so = SellerOrder::create([
        'order_id' => $o->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'seller_store_name' => 'Asha Toys',
        'seller_gstin' => '27ABCDE1234F1Z5',
        'seller_pickup_state' => 'Maharashtra',
        'status' => SellerOrderStatus::Shipped,
        'invoice_number' => 'S'.$seller->sellerProfile->id.'/2627/00001',
        'invoice_date' => '2026-11-03',
        'subtotal' => 99999,
        'discount_total' => 0,
        'grand_total' => 99999,
        'placed_at' => now()->subDays(3),
        ...$sellerOrder,
    ]);
    $line = OrderItem::create([
        'seller_order_id' => $so->id,
        'title' => 'Rainbow Stacking Rings',
        'sku' => 'RINGS-RED',
        'upid' => 'KHP0000000001',
        'seller_name' => 'Asha Toys',
        'unit_price' => 33333,
        'mrp' => 49900,
        'qty' => 3,
        'line_total' => 99999,
        'hsn_code' => '9503',
        'gst_rate' => 18,
        'gst_amount' => 15254,
        ...$item,
    ]);

    return ['sellerOrder' => $so->fresh(), 'item' => $line];
}

function refundUnits(SellerOrder $so, OrderItem $item, int $units, string $source = 'return_request', ?int $amount = null): void
{
    app(CustomerRefundServiceInterface::class)->createRefund($source, fake()->unique()->uuid(), (string) $so->id, [$item->id => $units], true, $amount);
}

test('a return refund on an invoiced order issues a numbered credit note reversing those units', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);

    refundUnits($so, $item, 1);

    $note = CreditNote::with('items')->sole();
    expect($note->credit_note_number)->toBe('C'.$seller->sellerProfile->id.'/2627/00001')
        ->and($note->credit_note_date->toDateString())->toBe('2026-11-06')
        ->and($note->reason)->toBe(CreditNoteReason::Return)
        ->and($note->invoice_number)->toBe($so->invoice_number)
        ->and($note->is_inter_state)->toBeFalse()
        ->and($note->place_of_supply)->toBe('Maharashtra')
        // 1 of 3 units: ₹999.99 / 3 and ₹152.54 / 3, rounded down; the last unit takes the remainder
        ->and($note->total_paise)->toBe(33333)
        ->and($note->gst_paise)->toBe(5084)
        ->and($note->taxable_paise)->toBe(28249)
        ->and($note->items->sole()->units)->toBe(1)
        ->and($note->items->sole()->hsn_code)->toBe('9503')
        ->and($note->taxSplit())->toBe(['cgst' => 2542, 'sgst' => 2542, 'igst' => 0]);

    // The next note gets the next number in the seller's own series
    refundUnits($so, $item, 2);
    expect(CreditNote::orderBy('credit_note_number')->pluck('credit_note_number')->all())
        ->toBe(['C'.$seller->sellerProfile->id.'/2627/00001', 'C'.$seller->sellerProfile->id.'/2627/00002']);
});

test('crediting every unit in parts gives back exactly the invoiced total and GST', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);

    refundUnits($so, $item, 1, 'undelivered_item');
    app(OrderService::class)->transitionSellerOrderStatus($so->fresh(), SellerOrderStatus::LostInTransit, 'admin', 1, 'Lost');

    $notes = CreditNote::with('items')->orderBy('credit_note_number')->get();
    expect($notes->pluck('reason')->all())->toBe([CreditNoteReason::Undelivered, CreditNoteReason::Lost])
        ->and($notes[1]->items->sole()->units)->toBe(2)
        ->and((int) $notes->sum('total_paise'))->toBe(99999)
        ->and((int) $notes->sum('gst_paise'))->toBe(15254);
});

test('an RTO credits the whole package once, and the refund after it adds no second note', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);

    app(OrderService::class)->transitionSellerOrderStatus($so, SellerOrderStatus::ReturnedToOrigin, 'shipping_service', 0);
    refundUnits($so, $item, 3, 'seller_order_cancellation');

    $note = CreditNote::sole();
    expect($note->reason)->toBe(CreditNoteReason::ReturnedToOrigin)
        ->and($note->total_paise)->toBe(99999);
});

test('nothing is credited before the order is invoiced, or for a ₹0 replacement order', function () {
    $seller = creditSeller();
    ['sellerOrder' => $notInvoiced] = invoicedOrder($seller, ['invoice_number' => null, 'invoice_date' => null, 'status' => SellerOrderStatus::Confirmed]);
    app(OrderService::class)->transitionSellerOrderStatus($notInvoiced, SellerOrderStatus::Cancelled, 'customer', 1, 'Changed my mind');

    ['sellerOrder' => $replacement, 'item' => $free] = invoicedOrder($seller, [], [], ['unit_price' => 0, 'line_total' => 0, 'gst_amount' => 0]);
    app(OrderService::class)->transitionSellerOrderStatus($replacement, SellerOrderStatus::ReturnedToOrigin, 'shipping_service', 0);

    expect(CreditNote::count())->toBe(0);
});

test('a smaller refund than the units are worth scales the credit note down', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);

    // Units worth ₹666.66; the admin refunds ₹333.33 after a failed QC
    refundUnits($so, $item, 2, 'return_request', 33333);

    $note = CreditNote::sole();
    // Half of the two units' ₹666.66 and ₹101.69 GST, rounded to the nearest paisa
    expect($note->total_paise)->toBe(33333)
        ->and($note->gst_paise)->toBe(5085);
});

test('a sale to another state is credited as IGST', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller, [], ['delivery_state' => 'Karnataka']);

    refundUnits($so, $item, 3);

    $note = CreditNote::sole();
    expect($note->is_inter_state)->toBeTrue()
        ->and($note->place_of_supply)->toBe('Karnataka')
        ->and($note->taxSplit())->toBe(['cgst' => 0, 'sgst' => 0, 'igst' => 15254]);
});

test('numbering starts again in a new financial year', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);
    refundUnits($so, $item, 1);

    $this->travelTo(CarbonImmutable::parse('2027-04-01 09:00:00', 'Asia/Kolkata'));
    refundUnits($so, $item, 1);

    expect(CreditNote::orderBy('created_at')->pluck('credit_note_number')->all())->toBe([
        'C'.$seller->sellerProfile->id.'/2627/00001',
        'C'.$seller->sellerProfile->id.'/2728/00001',
    ]);
});

test('the seller sees and prints their credit notes; another seller cannot open them', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);
    refundUnits($so, $item, 1);
    $note = CreditNote::sole();

    Livewire::actingAs($seller)->test('pages::seller.orders-show', ['sellerOrder' => (string) $so->id])
        ->assertSee($note->credit_note_number)
        ->assertSee('Sales return');

    $this->actingAs($seller)->get(route('seller.orders.credit-notes.show', $note))
        ->assertOk()
        ->assertSee('Credit Note')
        ->assertSee($note->credit_note_number)
        ->assertSee($so->invoice_number)
        ->assertSee('27ABCDE1234F1Z5')
        ->assertSee('₹333.33')
        ->assertSee('CGST')
        // The delivery address is part of a GST document; the phone number never is
        ->assertSee('14 Lake View Road')
        ->assertDontSee('9876543210');

    $this->actingAs(creditSeller())->get(route('seller.orders.credit-notes.show', $note))->assertNotFound();
});

test('issuing the invoice number keeps a snapshot of the seller, so later profile edits do not change the invoice', function () {
    $seller = creditSeller();
    $seller->sellerProfile->update(['pickup_address_line1' => '12 Market Road', 'pickup_city' => 'Pune', 'pickup_postal_code' => '411001']);
    ['sellerOrder' => $so] = invoicedOrder($seller, ['invoice_number' => null, 'invoice_date' => null]);

    $invoice = app(SellerOrderFulfillmentService::class)->getOrCreateInvoiceNumber((string) $so->id);
    $seller->sellerProfile->update(['legal_name' => 'Renamed Pvt Ltd', 'pickup_address_line1' => '99 New Street']);

    expect($so->fresh()->invoice_supplier)->toBe([
        'legal_name' => 'Asha Toys LLP',
        'gstin' => '27ABCDE1234F1Z5',
        'address' => '12 Market Road, Pune, Maharashtra, 411001',
        'state' => 'Maharashtra',
    ]);

    $this->actingAs($seller)->get(route('seller.orders.invoice', $so->id))
        ->assertOk()
        ->assertSee($invoice->invoiceNumber)
        ->assertSee('Asha Toys LLP')
        ->assertSee('12 Market Road')
        ->assertDontSee('Renamed Pvt Ltd');
});

test('the tax invoice shows HSN, taxable value, the CGST/SGST split and state codes, but never the phone', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so] = invoicedOrder($seller);

    $this->actingAs($seller)->get(route('seller.orders.invoice', $so->id))
        ->assertOk()
        ->assertSee('Tax Invoice')
        ->assertSee($so->invoice_number)
        ->assertSee('9503')
        ->assertSee('₹847.45')   // taxable: ₹999.99 − ₹152.54
        ->assertSee('₹76.27')    // CGST, half of ₹152.54
        ->assertSee('SGST / UTGST')
        ->assertSee('₹999.99')
        ->assertSee('Maharashtra (27)')
        ->assertSee('14 Lake View Road')
        ->assertDontSee('9876543210');

    // Not the seller's order, or no invoice yet: nothing to show
    $this->actingAs(creditSeller())->get(route('seller.orders.invoice', $so->id))->assertNotFound();
    ['sellerOrder' => $draft] = invoicedOrder($seller, ['invoice_number' => null, 'invoice_date' => null]);
    $this->actingAs($seller)->get(route('seller.orders.invoice', $draft->id))->assertNotFound();
});

test('a seller-funded coupon lowers the invoiced value and its GST; a platform-funded one is shown as paid by the platform', function () {
    $seller = creditSeller();
    ['sellerOrder' => $sellerFunded, 'item' => $item] = invoicedOrder($seller, [], [], ['coupon_discount_amount' => 11800, 'coupon_funded_by' => 'seller']);

    // ₹999.99 − ₹118 = ₹881.99, of which GST at 18% is ₹134.54
    expect($item->invoicedTotalPaise())->toBe(88199)
        ->and($item->invoicedGstPaise())->toBe(13454);

    $this->actingAs($seller)->get(route('seller.orders.invoice', $sellerFunded->id))
        ->assertSee('₹881.99')
        ->assertSee('Includes a discount of ₹118.00');

    refundUnits($sellerFunded, $item, 3);
    expect(CreditNote::sole()->total_paise)->toBe(88199)
        ->and(CreditNote::sole()->gst_paise)->toBe(13454);

    ['sellerOrder' => $platformFunded, 'item' => $platformItem] = invoicedOrder($seller, [], [], ['coupon_discount_amount' => 11800, 'coupon_funded_by' => 'platform']);
    expect($platformItem->invoicedTotalPaise())->toBe(99999);

    $this->actingAs($seller)->get(route('seller.orders.invoice', $platformFunded->id))
        ->assertSee('₹999.99')
        ->assertSee('Coupon paid by')
        ->assertSee('₹881.99');
});

test('the customer opens their invoice and credit notes from the order page; nobody else can', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller);
    refundUnits($so, $item, 1);
    $note = CreditNote::sole();
    $order = $so->order;
    $customer = User::find($order->user_id);

    Livewire::actingAs($customer)->test('pages::storefront.order-show', ['order' => $order->order_number])
        ->assertSeeHtml(route('orders.invoice', [$order->order_number, $so->id]))
        ->assertSee('Credit note '.$note->credit_note_number);

    $this->actingAs($customer)->get(route('orders.invoice', [$order->order_number, $so->id]))
        ->assertOk()->assertSee($so->invoice_number);
    $this->actingAs($customer)->get(route('orders.credit-note', [$order->order_number, $note->id]))
        ->assertOk()->assertSee($note->credit_note_number);

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get(route('orders.invoice', [$order->order_number, $so->id]))->assertNotFound();
    $this->actingAs($stranger)->get(route('orders.credit-note', [$order->order_number, $note->id]))->assertNotFound();

    // The seller order must belong to the order in the address
    ['sellerOrder' => $otherSo] = invoicedOrder($seller);
    $this->actingAs($customer)->get(route('orders.invoice', [$order->order_number, $otherSo->id]))->assertNotFound();
});

test('GST state codes match the GSTIN prefixes', function () {
    expect(GstStateCodes::for('Maharashtra'))->toBe('27')
        ->and(GstStateCodes::for(' karnataka '))->toBe('29')
        ->and(GstStateCodes::for('Dadra and Nagar Haveli and Daman and Diu'))->toBe('26')
        ->and(GstStateCodes::for('Atlantis'))->toBeNull()
        ->and(GstStateCodes::label('Delhi'))->toBe('Delhi (07)')
        ->and(array_keys(GstStateCodes::CODES))->toEqualCanonicalizing(CustomerAddressRules::STATES);
});

test('Manual Dispatch with the seller\'s own courier issues the invoice, so later returns get credit notes', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so, 'item' => $item] = invoicedOrder($seller, ['invoice_number' => null, 'invoice_date' => null, 'status' => SellerOrderStatus::Packed]);

    Livewire::actingAs($seller)->test('pages::seller.orders-show', ['sellerOrder' => (string) $so->id])
        ->set('courierName', 'DTDC')
        ->set('trackingNumber', 'D12345678')
        ->call('confirmShip')
        ->assertHasNoErrors();

    $so->refresh();
    expect($so->status)->toBe(SellerOrderStatus::Shipped)
        ->and($so->invoice_number)->toBe('S'.$seller->sellerProfile->id.'/2627/00001')
        ->and($so->invoice_date->toDateString())->toBe('2026-11-06')
        ->and($so->invoice_supplier['legal_name'])->toBe('Asha Toys LLP');

    $this->actingAs($seller)->get(route('seller.orders.invoice', $so->id))->assertOk()->assertSee($so->invoice_number);

    app(OrderService::class)->transitionSellerOrderStatus($so, SellerOrderStatus::ReturnedToOrigin, 'seller', $seller->id);
    expect(CreditNote::sole()->invoice_number)->toBe($so->invoice_number);
});

test('an order marked delivered without an invoice gets one, and an existing invoice is never replaced', function () {
    $seller = creditSeller();
    ['sellerOrder' => $noInvoice] = invoicedOrder($seller, ['invoice_number' => null, 'invoice_date' => null, 'status' => SellerOrderStatus::Packed]);
    app(OrderService::class)->transitionSellerOrderStatus($noInvoice, SellerOrderStatus::Delivered, 'admin', 1);
    expect($noInvoice->fresh()->invoice_number)->not->toBeNull();

    ['sellerOrder' => $invoiced] = invoicedOrder($seller, ['status' => SellerOrderStatus::Packed]);
    $number = $invoiced->invoice_number;
    app(OrderService::class)->transitionSellerOrderStatus($invoiced, SellerOrderStatus::Shipped, 'seller', 1);
    expect($invoiced->fresh()->invoice_number)->toBe($number);
});

test('the Ready to Ship button names the carrier in use', function () {
    $seller = creditSeller();
    ['sellerOrder' => $so] = invoicedOrder($seller, ['invoice_number' => null, 'invoice_date' => null, 'status' => SellerOrderStatus::Packed]);

    config(['shipping.default' => 'manual']);
    Livewire::actingAs($seller)->test('pages::seller.orders-show', ['sellerOrder' => (string) $so->id])
        ->assertSee('Ready to Ship (Manual)')
        ->assertDontSee('Ready to Ship (Ekart)');
});

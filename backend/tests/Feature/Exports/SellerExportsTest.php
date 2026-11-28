<?php

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Enums\ExportStatus;
use App\Exports\Models\Export;
use App\Exports\Services\ExportService;
use App\Exports\Support\CsvWriter;
use App\Models\User;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\PayoutStatus;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use App\Settlements\Models\SellerPayout;
use App\Settlements\Models\SellerPayoutBatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'Asia/Kolkata'));
});

/**
 * A delivered seller order with its settlement and fee ledger entries, created at the given IST time.
 */
function settledOrder(User $seller, string $number, string $createdAtIst, array $settlement = []): SellerOrderSettlement
{
    $createdAt = CarbonImmutable::parse($createdAtIst, 'Asia/Kolkata')->utc();
    $order = Order::create([
        'order_number' => $number,
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => 'intent-'.$number,
        'status' => OrderStatus::Completed,
        'delivery_address' => ['name' => 'Asha Verma', 'phone' => '9876543210', 'address_line' => '14 Lake View Road', 'city' => 'Pune', 'pincode' => '411001'],
        'delivery_state' => 'Maharashtra',
        'payment_method' => PaymentMethod::CashOnDelivery,
        'payment_status' => PaymentStatus::Completed,
        'items_mrp_total' => 100000,
        'discount_total' => 0,
        'delivery_fee' => 0,
        'grand_total' => 100000,
        'placed_at' => $createdAt->subDays(3),
    ]);
    $sellerOrder = SellerOrder::create([
        'order_id' => $order->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'seller_store_name' => 'Asha Toys',
        'status' => SellerOrderStatus::Delivered,
        'invoice_number' => 'INV-'.$number,
        'subtotal' => 100000,
        'discount_total' => 0,
        'grand_total' => 100000,
        'placed_at' => $createdAt->subDays(3),
        'delivered_at' => $createdAt,
    ]);

    $row = SellerOrderSettlement::create([
        'seller_order_id' => $sellerOrder->id,
        'order_id' => $order->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'gross_amount' => 100000,
        'total_deductions' => 15050,
        'net_payout' => 84950,
        'claimable_credits' => 0,
        'status' => SettlementStatus::OnHold,
        'return_window_days' => 7,
        ...$settlement,
    ]);
    $row->forceFill(['created_at' => $createdAt])->saveQuietly();

    foreach ([
        [LedgerEntryType::Sale, 100000],
        [LedgerEntryType::Commission, -10000],
        [LedgerEntryType::ClosingFee, -2000],
        [LedgerEntryType::GstOnFees, -2160],
        [LedgerEntryType::Tcs, -790],
        [LedgerEntryType::Tds, -100],
    ] as [$type, $amount]) {
        SellerLedgerEntry::create([
            'seller_profile_id' => $seller->sellerProfile->id,
            'seller_order_id' => $sellerOrder->id,
            'type' => $type,
            'amount' => $amount,
            'description' => $type->label(),
            'source_key' => Str::uuid()->toString(),
            'created_at' => $createdAt,
        ]);
    }

    return $row;
}

test('the settlements report has one row per settlement with fees from the ledger, money in rupees and IST dates', function () {
    $seller = exportingSeller();
    $settlement = settledOrder($seller, 'KH-1001', '2026-10-15 18:30');
    settledOrder($seller, 'KH-1002', '2026-10-20 09:00', ['status' => SettlementStatus::Void]);
    settledOrder($seller, 'KH-0999', '2026-09-30 23:00');

    ['export' => $export, 'rows' => $rows] = exportFor($seller, 'settlements', '2026-10-01', '2026-10-31');

    expect($export->status)->toBe(ExportStatus::Ready)
        ->and($export->row_count)->toBe(1)
        ->and($export->expires_at->toDateString())->toBe('2026-12-06')
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'Order number' => 'KH-1001',
            'Seller order ID' => $settlement->seller_order_id,
            'Type' => 'Order',
            'Invoice number' => 'INV-KH-1001',
            'Delivered on' => '2026-10-15 18:30',
            'Settlement created' => '2026-10-15 18:30',
            'Gross amount' => '1000.00',
            'Commission' => '100.00',
            'Closing fee' => '20.00',
            'Shipping fee' => '0.00',
            'GST on fees' => '21.60',
            'TCS' => '7.90',
            'TDS' => '1.00',
            'Total deductions' => '150.50',
            'Net payout' => '849.50',
            'Status' => 'On Hold',
        ]);

    // Void settlements only on request
    $withVoid = exportFor($seller, 'settlements', '2026-10-01', '2026-10-31', ['include_void' => true]);
    expect($withVoid['rows'])->toHaveCount(2);
});

test('settlements report totals match the monthly statement page', function () {
    $seller = exportingSeller();
    settledOrder($seller, 'KH-2001', '2026-10-03 12:00');
    settledOrder($seller, 'KH-2002', '2026-10-28 12:00');

    $rows = exportFor($seller, 'settlements', '2026-10-01', '2026-10-31')['rows'];
    $statement = Livewire::actingAs($seller)->test('pages::seller.payments-statement')
        ->set('year', 2026)->set('month', 10)->instance()->aggregates();

    $sum = fn (string $column) => (int) round(collect($rows)->sum(fn ($row) => (float) $row[$column]) * 100);

    expect($sum('Gross amount'))->toBe($statement['gross']->getPaise())
        ->and($sum('Net payout'))->toBe($statement['net']->getPaise())
        ->and($sum('Commission'))->toBe($statement['commission']->getPaise())
        ->and($sum('TCS'))->toBe($statement['tcs']->getPaise());
});

test('the ledger running balance carries over from one range to the next', function () {
    $seller = exportingSeller();
    settledOrder($seller, 'KH-3001', '2026-09-10 12:00');
    settledOrder($seller, 'KH-3002', '2026-10-10 12:00');

    $september = exportFor($seller, 'ledger', '2026-09-01', '2026-09-30')['rows'];
    $october = exportFor($seller, 'ledger', '2026-10-01', '2026-10-31')['rows'];

    expect($september)->toHaveCount(6)
        ->and(end($september)['Running balance'])->toBe('849.50')
        ->and($october[0]['Type'])->toBe('Item Sale')
        ->and($october[0]['Order number'])->toBe('KH-3002')
        ->and($october[0]['Amount'])->toBe('1000.00')
        ->and($october[0]['Running balance'])->toBe('1849.50')
        ->and($october[1]['Amount'])->toBe('-100.00')
        ->and(end($october)['Running balance'])->toBe('1699.00');
});

test('the payouts report lists bank payouts with UTR and masked account', function () {
    $seller = exportingSeller();
    $batch = SellerPayoutBatch::create(['batch_number' => 'PB-2026-44', 'cutoff_date' => '2026-10-31', 'status' => 'completed']);
    $payout = SellerPayout::create([
        'payout_batch_id' => $batch->id,
        'seller_profile_id' => $seller->sellerProfile->id,
        'gross_settlement_amount' => 84950,
        'carried_balance_deduction' => 0,
        'net_amount' => 84950,
        'status' => PayoutStatus::Paid,
        'bank_account_holder' => 'Asha Toys LLP',
        'bank_account_number_masked' => 'XXXXXX4321',
        'bank_ifsc' => 'HDFC0001234',
        'bank_fingerprint' => 'fp',
        'utr' => 'UTR123456',
        'paid_at' => now(),
    ]);
    $payout->forceFill(['created_at' => CarbonImmutable::parse('2026-11-01 11:00', 'Asia/Kolkata')->utc()])->saveQuietly();

    $rows = exportFor($seller, 'payouts', '2026-11-01', '2026-11-06')['rows'];

    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray([
        'Payout created' => '2026-11-01 11:00',
        'Batch number' => 'PB-2026-44',
        'Cutoff date' => '2026-10-31',
        'Net amount' => '849.50',
        'Status' => 'Paid / Disbursed',
        'Bank account' => 'XXXXXX4321',
        'UTR' => 'UTR123456',
    ]);
});

test('no report file contains the buyer\'s name, address or phone', function () {
    $seller = exportingSeller();
    settledOrder($seller, 'KH-4001', '2026-10-10 12:00');

    foreach (['settlements', 'ledger', 'payouts'] as $report) {
        $export = exportFor($seller, $report, '2026-10-01', '2026-10-31')['export'];
        $contents = Storage::disk('local')->get($export->file_path);

        expect($contents)->not->toContain('Asha Verma')->not->toContain('9876543210')->not->toContain('Lake View');
    }
});

test('a seller sees and downloads only their own exports', function () {
    $owner = exportingSeller();
    $other = exportingSeller();
    settledOrder($owner, 'KH-5001', '2026-10-10 12:00');
    $export = exportFor($owner, 'settlements', '2026-10-01', '2026-10-31')['export'];

    $this->actingAs($other)->get(route('seller.reports.download', $export))->assertForbidden();
    Livewire::actingAs($other)->test('pages::seller.reports-index')->assertDontSeeHtml('data-test="download-export"');

    $response = $this->actingAs($owner)->get(route('seller.reports.download', $export));
    $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    expect($response->headers->get('content-disposition'))->toContain('settlements-2026-10-01-to-2026-10-31.csv')
        ->and($export->fresh()->downloaded_at)->not->toBeNull();
});

test('the reports page requests a report and lists it ready to download', function () {
    $seller = exportingSeller();
    settledOrder($seller, 'KH-6001', '2026-10-10 12:00');

    Livewire::actingAs($seller)
        ->test('pages::seller.reports-index')
        ->assertSet('from', '2026-10-01')
        ->assertSet('to', '2026-10-31')
        ->set('report', 'settlements')
        ->call('requestReport')
        ->assertHasNoErrors()
        ->assertSee('Your report is being built')
        ->assertSee('Ready')
        ->assertSeeHtml('data-test="download-export"');

    expect(Export::sole()->status)->toBe(ExportStatus::Ready);

    $this->actingAs($seller)->get(route('seller.reports.index'))->assertOk()->assertSee('Settlements');
});

test('text that would run as a spreadsheet formula is made harmless', function () {
    expect(CsvWriter::guard('=HYPERLINK("http://x","click")'))->toBe('\'=HYPERLINK("http://x","click")')
        ->and(CsvWriter::guard('+cmd'))->toBe("'+cmd")
        ->and(CsvWriter::guard('@SUM(A1)'))->toBe("'@SUM(A1)")
        ->and(CsvWriter::guard('-2+3'))->toBe("'-2+3")
        ->and(CsvWriter::guard('-150.50'))->toBe('-150.50')
        ->and(CsvWriter::guard('Wooden train'))->toBe('Wooden train')
        ->and(CsvWriter::guard(null))->toBe('');
});

test('an identical request reuses the existing export, and a seller has at most 3 building at once', function () {
    $seller = exportingSeller();
    $service = app(ExportService::class);
    $filters = fn (string $from) => ExportFilters::fromArray(['from' => $from, 'to' => '2026-10-31']);

    $first = $service->requestForSeller($seller->sellerProfile->id, $seller->id, 'ledger', $filters('2026-10-01'));
    $again = $service->requestForSeller($seller->sellerProfile->id, $seller->id, 'ledger', $filters('2026-10-01'));
    expect($again->id)->toBe($first->id)->and(Export::count())->toBe(1);

    // Hold three exports in the queue
    Export::query()->update(['status' => ExportStatus::Queued->value]);
    Export::create(['seller_profile_id' => $seller->sellerProfile->id, 'requested_by_type' => 'user', 'requested_by_id' => $seller->id, 'report' => 'payouts', 'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31', 'options' => []], 'status' => ExportStatus::Queued]);
    Export::create(['seller_profile_id' => $seller->sellerProfile->id, 'requested_by_type' => 'user', 'requested_by_id' => $seller->id, 'report' => 'payouts', 'filters' => ['from' => '2026-09-01', 'to' => '2026-09-30', 'options' => []], 'status' => ExportStatus::Running]);

    expect(fn () => $service->requestForSeller($seller->sellerProfile->id, $seller->id, 'settlements', $filters('2026-10-01')))
        ->toThrow(ValidationException::class, 'You already have 3 reports being built');
});

test('date ranges are checked', function (string $from, string $to, string $error) {
    $seller = exportingSeller();

    try {
        app(ExportService::class)->requestForSeller($seller->sellerProfile->id, $seller->id, 'ledger', ExportFilters::fromArray(['from' => $from, 'to' => $to]));
        $this->fail('Should not queue');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($error);
    }
})->with([
    'end before start' => ['2026-10-31', '2026-10-01', 'to'],
    'longer than 366 days' => ['2025-01-01', '2026-10-31', 'to'],
    'starts in the future' => ['2026-11-07', '2026-11-30', 'from'],
]);

test('a report that breaks, or has too many rows, fails with a message the seller can read', function () {
    $seller = exportingSeller();
    settledOrder($seller, 'KH-7001', '2026-10-10 12:00');

    config(['exports.max_rows' => 3]);
    $tooMany = exportFor($seller, 'ledger', '2026-10-01', '2026-10-31')['export'];
    expect($tooMany->status)->toBe(ExportStatus::Failed)
        ->and($tooMany->error)->toBe('Too many rows. Choose a shorter date range.')
        ->and($tooMany->file_path)->toBeNull();

    app()->bind('broken-report', fn () => new class implements ExportReport
    {
        public function label(): string
        {
            return 'Broken';
        }

        public function description(): string
        {
            return 'Always fails.';
        }

        public function options(): array
        {
            return [];
        }

        public function headings(): array
        {
            return ['A'];
        }

        public function rows(ExportScope $scope, ExportFilters $filters): iterable
        {
            throw new RuntimeException('database went away');
        }
    });
    config(['exports.reports.broken' => 'broken-report']);

    $broken = exportFor($seller, 'broken', '2026-10-01', '2026-10-31')['export'];
    expect($broken->status)->toBe(ExportStatus::Failed)
        ->and($broken->error)->toBe('Something went wrong while building this report. Please try again.');

    Livewire::actingAs($seller)->test('pages::seller.reports-index')
        ->assertSee('Too many rows')
        ->assertDontSee('database went away')
        ->assertSee('Try again');
});

test('prune deletes expired files but keeps the row, and fails exports stuck building', function () {
    $seller = exportingSeller();
    $export = exportFor($seller, 'ledger', '2026-10-01', '2026-10-31')['export'];
    $path = $export->file_path;
    Storage::disk('local')->assertExists($path);

    $stuck = Export::create([
        'seller_profile_id' => $seller->sellerProfile->id, 'requested_by_type' => 'user', 'requested_by_id' => $seller->id,
        'report' => 'payouts', 'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31', 'options' => []],
        'status' => ExportStatus::Running, 'started_at' => now()->subHours(2),
    ]);

    $this->travel(31)->days();
    $this->artisan('exports:prune')->assertSuccessful();

    Storage::disk('local')->assertMissing($path);
    expect($export->fresh()->status)->toBe(ExportStatus::Expired)
        ->and($export->fresh()->file_path)->toBeNull()
        ->and($stuck->fresh()->status)->toBe(ExportStatus::Failed);

    $this->actingAs($seller)->get(route('seller.reports.download', $export))->assertNotFound();
});

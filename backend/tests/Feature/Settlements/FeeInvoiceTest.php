<?php

use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Models\SellerFeeInvoice;
use App\Settlements\Models\SellerLedgerEntry;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/fee-invoices.md: Khilauna's monthly GST tax invoice to each seller for its fees

function feeInvoiceSeller(string $state = 'Haryana'): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $user->id, 'legal_name' => 'Gift Ki Dukan', 'pickup_state' => $state, 'gstin' => '06ABCDE1234F1Z5']);

    return $user->fresh();
}

function feeEntry(int $sellerId, LedgerEntryType $type, int $amount, string $key): void
{
    SellerLedgerEntry::create([
        'seller_profile_id' => $sellerId, 'seller_order_id' => 'so-'.$key, 'order_item_id' => null, 'payout_id' => null,
        'type' => $type, 'amount' => $amount, 'description' => $type->label(), 'source_key' => $key.'#'.$sellerId, 'created_at' => now(),
    ]);
}

/** November: two orders' fees, one of them later cancelled in the same month; a sale and TCS that are not fees. */
function feeMonth(int $sellerId): void
{
    foreach (['A', 'B'] as $order) {
        feeEntry($sellerId, LedgerEntryType::Sale, 29300, "settlement:{$order}:sale:1");
        feeEntry($sellerId, LedgerEntryType::Commission, -586, "settlement:{$order}:commission:1");
        feeEntry($sellerId, LedgerEntryType::ClosingFee, -500, "settlement:{$order}:closing_fee:1");
        feeEntry($sellerId, LedgerEntryType::ShippingFee, -9000, "settlement:{$order}:shipping_fee:1");
        feeEntry($sellerId, LedgerEntryType::GstOnFees, -1815, "settlement:{$order}:gst_on_fees:1");
        feeEntry($sellerId, LedgerEntryType::Tcs, -124, "settlement:{$order}:tcs:1");
    }
    // Order B cancelled: every entry reversed
    foreach (['sale' => 29300, 'commission' => -586, 'closing_fee' => -500, 'shipping_fee' => -9000, 'gst_on_fees' => -1815, 'tcs' => -124] as $kind => $amount) {
        feeEntry($sellerId, LedgerEntryType::Reversal, -$amount, "reversal:settlement:B:{$kind}:1");
    }
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'Asia/Kolkata'));
});

test('the month\'s fees, less those reversed, become one GST invoice per seller in Khilauna\'s own series', function () {
    $user = feeInvoiceSeller();
    $sellerId = $user->sellerProfile->id;
    feeMonth($sellerId);
    $this->travelTo(CarbonImmutable::parse('2026-12-01 03:15:00', 'Asia/Kolkata'));

    // Dry run first
    $this->artisan('settlements:fee-invoices')->expectsOutputToContain('Dry run')->assertSuccessful();
    expect(SellerFeeInvoice::count())->toBe(0);

    $this->artisan('settlements:fee-invoices --apply')->assertSuccessful();
    $invoice = SellerFeeInvoice::sole();
    expect($invoice->invoice_number)->toBe('KF/2627/00001')
        ->and($invoice->period)->toBe('2026-11')
        ->and($invoice->invoice_date->toDateString())->toBe('2026-11-30')
        ->and(array_column($invoice->lines, 'taxable', 'key'))->toBe(['commission' => 586, 'closing' => 500, 'shipping' => 9000])
        ->and(array_column($invoice->lines, 'sac', 'key'))->toBe(['commission' => '998599', 'closing' => '998599', 'shipping' => '996812'])
        ->and($invoice->taxable_paise)->toBe(10086)
        ->and($invoice->gst_paise)->toBe(105 + 90 + 1620)
        ->and($invoice->ledger_gst_paise)->toBe(1815)
        ->and($invoice->total_paise)->toBe(10086 + 1815)
        ->and($invoice->is_inter_state)->toBeFalse()
        ->and($invoice->taxSplit())->toBe(['cgst' => 907, 'sgst' => 908, 'igst' => 0])
        ->and($invoice->supplier['gstin'])->toBe('06DBDPK9901F1ZR')
        ->and($invoice->recipient['legal_name'])->toBe('Gift Ki Dukan');

    // Running again issues nothing new
    $this->artisan('settlements:fee-invoices --apply')->expectsOutputToContain('exists')->assertSuccessful();
    expect(SellerFeeInvoice::count())->toBe(1);
});

test('a seller in another state is charged IGST, and numbers continue in the series', function () {
    $haryana = feeInvoiceSeller();
    $bihar = feeInvoiceSeller('Bihar');
    feeMonth($haryana->sellerProfile->id);
    feeMonth($bihar->sellerProfile->id);

    $this->artisan('settlements:fee-invoices --month=2026-11 --apply')->assertSuccessful();

    $invoice = SellerFeeInvoice::where('seller_profile_id', $bihar->sellerProfile->id)->sole();
    expect($invoice->is_inter_state)->toBeTrue()->and($invoice->taxSplit()['igst'])->toBe(1815)
        ->and(SellerFeeInvoice::orderBy('invoice_number')->pluck('invoice_number')->all())->toBe(['KF/2627/00001', 'KF/2627/00002']);
});

test('a month where reversals outweigh the fees gets no invoice', function () {
    $user = feeInvoiceSeller();
    $sellerId = $user->sellerProfile->id;
    // Only a reversal of last month's fees this month
    feeEntry($sellerId, LedgerEntryType::Reversal, 9000, 'reversal:settlement:OLD:shipping_fee:1');

    $this->artisan('settlements:fee-invoices --month=2026-11 --apply')->expectsOutputToContain('net_credit')->assertSuccessful();
    expect(SellerFeeInvoice::count())->toBe(0);
});

test('the seller opens their own fee invoice from Payments; nobody else can', function () {
    $user = feeInvoiceSeller();
    feeMonth($user->sellerProfile->id);
    $this->artisan('settlements:fee-invoices --month=2026-11 --apply')->assertSuccessful();
    $invoice = SellerFeeInvoice::sole();

    $this->actingAs($user)->get(route('seller.payments.index'))->assertOk()->assertSee('KF/2627/00001')->assertSee('data-test="seller-fee-invoice-link"', false);
    $this->actingAs($user)->get(route('seller.fee-invoices.show', $invoice))->assertOk()
        ->assertSee('Tax Invoice')->assertSee('06DBDPK9901F1ZR')->assertSee('996812')->assertSee('₹119.01')->assertSee('CGST');

    $other = feeInvoiceSeller();
    $this->actingAs($other)->get(route('seller.fee-invoices.show', $invoice))->assertNotFound();
});

test('admin lists the fee invoices and prints them', function () {
    Artisan::call('permissions:sync');
    $user = feeInvoiceSeller();
    feeMonth($user->sellerProfile->id);
    $this->artisan('settlements:fee-invoices --month=2026-11 --apply')->assertSuccessful();

    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Settlements '.uniqid(), 'admin');
    $role->givePermissionTo([AdminPermissions::SETTLEMENTS_VIEW]);
    $admin->assignRole($role);

    Livewire::actingAs($admin->fresh(), 'admin')->test('pages::admin.fee-invoices')->assertSee('KF/2627/00001')->assertSee('Gift Ki Dukan');
    $this->actingAs($admin->fresh(), 'admin')->get(route('admin.fee-invoices.show', SellerFeeInvoice::sole()))->assertOk()->assertSee('KF/2627/00001');
});

<?php

use App\Fees\Contracts\FeeCalculatorInterface;
use App\Fees\Models\FeeClosingSlab;
use App\Fees\Models\FeeCommissionSlab;
use App\Fees\Models\FeeSchedule;
use App\Fees\Models\FeeShippingSlab;
use App\Fees\Services\FlatShippingRateService;
use App\Models\Admin;
use App\Shared\Enums\FeeScheduleStatus;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Khilauna's flat shipping rate for sellers, edited in one form (Admin → Fee Schedules → Shipping rate)

function rateSchedule(): FeeSchedule
{
    $schedule = FeeSchedule::create([
        'name' => 'Khilauna Standard', 'version' => 1, 'status' => FeeScheduleStatus::Active, 'effective_from' => now()->subDay(),
        'gst_rate' => 18.00, 'tcs_rate' => 0.50, 'tds_standard_rate' => 0.10, 'tds_no_pan_rate' => 5.00, 'default_weight_grams' => 500,
    ]);
    FeeCommissionSlab::create(['fee_schedule_id' => $schedule->id, 'vertical_id' => null, 'min_price' => 0, 'max_price' => null, 'rate_bps' => 200]);
    FeeClosingSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'fee_amount' => 500]);
    // Zone slabs as they were before: different by zone
    foreach (['local' => 2800, 'regional' => 3000, 'national' => 4900] as $zone => $fee) {
        FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'zone' => $zone, 'min_weight_grams' => 0, 'max_weight_grams' => null, 'fee_amount' => $fee, 'is_default' => true]);
    }

    return $schedule;
}

function rateAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Fees '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

test('the flat rate is "up to X = ₹Y, then +₹Z per extra kg", part of a kg counting as a kg', function () {
    expect(FlatShippingRateService::priceFor(500, 2000, 9000, 3500))->toBe(9000)
        ->and(FlatShippingRateService::priceFor(2000, 2000, 9000, 3500))->toBe(9000)
        ->and(FlatShippingRateService::priceFor(2001, 2000, 9000, 3500))->toBe(12500)
        ->and(FlatShippingRateService::priceFor(5390, 2000, 9000, 3500))->toBe(9000 + 4 * 3500)
        ->and(FlatShippingRateService::priceFor(80000, 2000, 9000, 3500))->toBe(9000 + 48 * 3500); // capped at 50 kg
});

test('saving activates a new schedule with the same slabs in every zone, keeping the other fees', function () {
    $old = rateSchedule();
    $service = app(FlatShippingRateService::class);
    expect($service->current()['flat'])->toBeFalse();

    $new = $service->apply(2000, 9000, 3500);

    expect($new->status)->toBe(FeeScheduleStatus::Active)->and($old->fresh()->status)->toBe(FeeScheduleStatus::Archived)
        ->and($new->commissionSlabs()->value('rate_bps'))->toBe(200)->and($new->closingSlabs()->value('fee_amount'))->toBe(500)
        ->and($service->current())->toBe(['base_grams' => 2000, 'base_paise' => 9000, 'per_kg_paise' => 3500, 'flat' => true]);

    // Sellers are charged it for any zone: ₹90 + 18% for a small parcel, by charged weight above 2 kg
    $fees = app(FeeCalculatorInterface::class);
    expect($fees->shippingRateWithGst(400))->toBe(10620)->and($fees->shippingRateWithGst(5390))->toBe((int) round(23000 * 1.18));
});

test('admin sets the rate in one form; viewing needs fees.view and saving fees.manage', function () {
    rateSchedule();

    Livewire::actingAs(rateAdmin([AdminPermissions::FEES_VIEW, AdminPermissions::FEES_MANAGE]), 'admin')->test('pages::admin.shipping-rate')
        ->set('baseKg', '2')->set('baseRupees', '90')->set('perKgRupees', '35')
        ->assertSeeHtml('data-test="rate-examples"')->assertSee('₹125')->assertSee('₹106.20')
        ->call('save')->assertHasNoErrors()->assertSeeHtml('data-test="rate-saved"');
    expect(app(FlatShippingRateService::class)->current()['per_kg_paise'])->toBe(3500);

    Livewire::actingAs(rateAdmin([AdminPermissions::FEES_VIEW]), 'admin')->test('pages::admin.shipping-rate')
        ->assertDontSeeHtml('data-test="rate-save"')->call('save')->assertForbidden();
});

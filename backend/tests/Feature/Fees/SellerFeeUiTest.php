<?php

use App\Fees\Models\FeeClosingSlab;
use App\Fees\Models\FeeCommissionSlab;
use App\Fees\Models\FeeSchedule;
use App\Fees\Models\FeeShippingSlab;
use App\Models\SellerProfile;
use App\Models\User;
use App\Shared\Enums\FeeScheduleStatus;
use App\Shared\Enums\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('seller can view fee calculator page and receive live quote', function () {
    $schedule = FeeSchedule::create([
        'name' => 'Active Sched',
        'version' => 1,
        'status' => FeeScheduleStatus::Active,
        'effective_from' => now()->subDay(),
        'gst_rate' => 18.00,
        'tcs_rate' => 0.50,
        'tds_standard_rate' => 0.10,
        'tds_no_pan_rate' => 5.00,
        'default_weight_grams' => 500,
    ]);
    FeeCommissionSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'rate_bps' => 1000]);
    FeeClosingSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'fee_amount' => 2000]);
    FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'min_weight_grams' => 0, 'max_weight_grams' => null, 'zone' => ShippingZone::National, 'fee_amount' => 5000, 'is_default' => true]);

    $sellerUser = User::factory()->create();
    $seller = SellerProfile::factory()->approved()->create(['user_id' => $sellerUser->id]);

    $this->actingAs($sellerUser)
        ->get(route('seller.fees.calculator'))
        ->assertOk()
        ->assertSee('Seller Fee & Payout Calculator', escape: false);

    // Test livewire reactivity
    Livewire::actingAs($sellerUser)
        ->test('pages::seller.fee-calculator')
        ->set('price', '1000')
        ->set('productGstRate', '12')
        ->set('weightGrams', '500')
        ->set('zone', 'national')
        ->assertSee('₹794.05') // Net payout
        ->assertSee('₹35.95'); // Claimable credits
});

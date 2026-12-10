<?php

use App\Models\Admin;
use App\Models\SellerProfile;
use App\Stores\Services\StoreProvisioning;
use App\Stores\Services\StoreSettings;

// Flux's checkbox, switch, dropdown and modal only work when its script is on the page. The seller and admin
// layouts once left it out, so the store's "Accept orders" checkbox could not be ticked.

test('the seller panel loads the Flux script', function () {
    $merchant = SellerProfile::factory()->approved()->create();
    $store = app(StoreProvisioning::class)->create($merchant, StoreSettings::ownerFields([
        'name' => 'Sector Market', 'address_line1' => '12 Sector 10', 'city' => 'Noida', 'state' => 'Uttar Pradesh',
        'postal_code' => '201301', 'lat' => 28.5355, 'lng' => 77.3910, 'delivery_radius_m' => 3000, 'avg_prep_minutes' => 5,
        'delivery_mode' => 'platform_pool', 'min_order_paise' => 0, 'is_open' => false, 'hours' => ['mon' => '09:00-22:00'],
    ]));

    $this->actingAs($merchant->user)->get(route('seller.stores.edit', $store->id))
        ->assertOk()->assertSee('/flux/flux', false);
});

test('the admin panel loads the Flux script', function () {
    $admin = Admin::factory()->superAdmin()->create();

    $this->actingAs($admin, 'admin')->get(route('admin.customers'))
        ->assertOk()->assertSee('/flux/flux', false);
});

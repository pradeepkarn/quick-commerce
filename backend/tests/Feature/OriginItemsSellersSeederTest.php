<?php

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Stores\Tenancy\MerchantScope;
use Database\Seeders\OriginItemsSellersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the originitems sellers are created approved and only once', function () {
    $this->seed(OriginItemsSellersSeeder::class);
    $this->seed(OriginItemsSellersSeeder::class);

    $sellers = SellerProfile::query()->orderBy('id')->get();

    expect($sellers->pluck('store_slug')->all())->toBe(['origin-items', 'giftkidukan'])
        ->and($sellers->every(fn ($s) => $s->status === SellerStatus::Approved))->toBeTrue()
        ->and($sellers->pluck('pickup_city')->unique()->all())->toBe(['Faridabad']);

    $stores = Store::withoutGlobalScope(MerchantScope::class)->orderBy('id')->get();
    expect($stores->pluck('city')->all())->toBe(['Faridabad', 'Noida'])
        ->and($stores->pluck('lat')->all())->toBe(['28.408900', '28.535500']);
    foreach ($stores as $store) {
        $this->assertDatabaseHas('store_staff', ['store_id' => $store->id, 'user_id' => $store->merchant->user_id, 'role' => 'owner']);
    }
});

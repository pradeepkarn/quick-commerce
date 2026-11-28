<?php

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use Database\Seeders\OriginItemsSellersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the originitems sellers are created approved, matching the import mapping, and only once', function () {
    $this->seed(OriginItemsSellersSeeder::class);
    $this->seed(OriginItemsSellersSeeder::class);

    $sellers = SellerProfile::query()->orderBy('id')->get();

    expect($sellers->pluck('store_slug')->all())->toBe(['origin-items', 'giftkidukan'])
        ->and($sellers->every(fn ($s) => $s->status === SellerStatus::Approved))->toBeTrue()
        ->and($sellers->pluck('pickup_city')->unique()->all())->toBe(['Faridabad'])
        ->and(config('catalog_import.originitems.sellers'))->toMatchArray(['1' => 'origin-items', '4' => 'giftkidukan']);
});

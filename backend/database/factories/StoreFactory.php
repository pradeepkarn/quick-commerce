<?php

namespace Database\Factories;

use App\Models\SellerProfile;
use App\Models\Store;
use App\Stores\Services\OpeningHours;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Store> */
class StoreFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'merchant_id' => SellerProfile::factory()->approved(),
            'name' => 'Test market',
            'address_line1' => '1 Market Road',
            'city' => 'Noida',
            'state' => 'Uttar Pradesh',
            'postal_code' => '201301',
            'lat' => 28.57,
            'lng' => 77.32,
            'delivery_radius_m' => 50000,
            'opening_hours' => OpeningHours::fromForm(array_fill_keys(OpeningHours::DAYS, '00:00-12:00, 12:00-00:00')),
            'is_open' => true,
            'avg_prep_minutes' => 5,
        ];
    }
}

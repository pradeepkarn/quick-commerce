<?php

namespace Database\Factories;

use App\Catalog\Models\SellerProductDeclaration;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SellerProductDeclaration>
 */
class SellerProductDeclarationFactory extends Factory
{
    protected $model = SellerProductDeclaration::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seller_profile_id' => SellerProfile::factory(),
            'product_id' => Product::factory(),
            'country_of_origin' => 'IN',
            'manufacturer_name' => 'Toy Works Pvt Ltd',
            'manufacturer_address' => 'Plot 42, MIDC Industrial Area, Mumbai 400093',
            'consumer_care' => 'Toy Works Pvt Ltd, 1800 000 0000, care@toyworks.example',
            'declared_at' => now(),
        ];
    }
}

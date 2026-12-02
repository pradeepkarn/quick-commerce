<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        // Sprynt's starter product types and their form fields: needed on every install, safe to run again
        $this->call(StarterProductTypesSeeder::class);

        if (app()->isLocal()) {
            $this->call([
                AdminSeeder::class,
                AdminRoleSeeder::class,
                SellerSeeder::class,
                CatalogSeeder::class,
                ProductSeeder::class,
                ContentSeeder::class,
                // Commission and fees: without a schedule, delivered orders can't settle the seller
                FeeScheduleSeeder::class,
            ]);
        }
    }
}

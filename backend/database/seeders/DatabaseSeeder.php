<?php

namespace Database\Seeders;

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
        // Sprynt's starter product types and their form fields: needed on every install, safe to run again
        $this->call(StarterProductTypesSeeder::class);

        if (app()->isLocal()) {
            $this->call([
                AdminSeeder::class,
                AdminRoleSeeder::class,
                CatalogSeeder::class,
                // The two demo stores and their grocery and household items
                OriginItemsSellersSeeder::class,
                GroceryProductSeeder::class,
                // Commission and fees: without a schedule, delivered orders can't settle the seller
                FeeScheduleSeeder::class,
                // Phone logins for the customer, seller and rider apps (backend/README.md)
                AppTestAccountsSeeder::class,
            ]);
        }
    }
}

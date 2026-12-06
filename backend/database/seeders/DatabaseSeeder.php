<?php

namespace Database\Seeders;

use App\Billing\Services\BillingService;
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
        // Merchant plans and billing settings (edited in admin afterwards)
        $this->call(PlanSeeder::class);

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
            // The demo merchants start on the free trial, like a newly approved merchant
            app(BillingService::class)->startMissingTrials();
        }
    }
}

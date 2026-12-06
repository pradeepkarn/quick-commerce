<?php

namespace Database\Seeders;

use App\Billing\Models\BillingSetting;
use App\Billing\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * The starting merchant plans (docs/prompts/saas-billing.md, D1). Admins change them in Admin -> Plans & Billing;
 * running this again never overwrites a plan that already exists.
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['code' => 'starter', 'name' => 'Starter', 'description' => 'One shop getting started.', 'monthly_price_paise' => 49900,
                'max_stores' => 1, 'max_listings_per_store' => 300, 'max_staff' => 2, 'max_riders' => 2, 'sort_order' => 1],
            ['code' => 'growth', 'name' => 'Growth', 'description' => 'A busy shop or a few branches.', 'monthly_price_paise' => 149900,
                'max_stores' => 3, 'max_listings_per_store' => 2000, 'max_staff' => 10, 'max_riders' => 10, 'sort_order' => 2],
            ['code' => 'pro', 'name' => 'Pro', 'description' => 'No limits.', 'monthly_price_paise' => 399900,
                'max_stores' => null, 'max_listings_per_store' => null, 'max_staff' => null, 'max_riders' => null, 'sort_order' => 3],
        ];

        foreach ($plans as $plan) {
            Plan::query()->firstOrCreate(['code' => $plan['code']], $plan + ['is_public' => true, 'is_active' => true]);
        }

        $settings = BillingSetting::current();
        if ($settings->trial_plan_id === null) {
            $settings->update(['trial_plan_id' => Plan::query()->where('code', 'starter')->value('id')]);
        }
    }
}

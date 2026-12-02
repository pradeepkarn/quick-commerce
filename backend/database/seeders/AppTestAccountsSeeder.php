<?php

namespace Database\Seeders;

use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\User;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phone logins for trying the three apps against a local backend. Local only; run after the demo seeders:
 *
 *     php artisan db:seed --class=AppTestAccountsSeeder
 *
 * - Customer 9000000003 (any new number also signs up)
 * - Seller   9000000001: the demo seller that owns most listings, so its orders show in the seller app
 * - Rider    9000000002: online, paid per order
 *
 * With SMS_DRIVER=log the one-time code is written to storage/logs/laravel.log ("Login OTP for ...").
 */
class AppTestAccountsSeeder extends Seeder
{
    public const CUSTOMER_PHONE = '9000000003';

    public const SELLER_PHONE = '9000000001';

    public const RIDER_PHONE = '9000000002';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('AppTestAccountsSeeder is for local testing only.');
        }

        User::query()->updateOrCreate(['phone' => self::CUSTOMER_PHONE], ['name' => 'Test Customer', 'is_active' => true, 'password' => Str::random(64)]);

        // The seller with the most active listings, so the customer's orders reach it
        $seller = SellerProfile::query()
            ->withCount(['listings' => fn ($q) => $q->where('status', 'active')->where('stock', '>', 0)])
            ->orderByDesc('listings_count')
            ->first();
        if ($seller !== null) {
            User::query()->where('phone', self::SELLER_PHONE)->whereKeyNot($seller->user_id)->update(['phone' => null]);
            $seller->user->forceFill(['phone' => self::SELLER_PHONE])->save();
            $this->command?->info("Seller {$seller->store_name}: ".self::SELLER_PHONE);
        }

        $riderUser = User::query()->updateOrCreate(['phone' => self::RIDER_PHONE], ['name' => 'Test Rider', 'is_active' => true, 'password' => Str::random(64)]);
        Rider::query()->updateOrCreate(
            ['user_id' => $riderUser->id],
            ['name' => 'Test Rider', 'phone' => self::RIDER_PHONE, 'vehicle_type' => 'bike', 'pay_type' => 'commission', 'is_online' => true, 'is_active' => true],
        );

        // Cash on delivery on; online payment stays off until real Razorpay test keys are in .env
        PaymentSetting::query()->firstOrCreate([], ['cod_enabled' => true, 'online_enabled' => false, 'mode' => 'test', 'pending_expiry_minutes' => 30]);
        Cache::forget(PaymentSettingsService::CACHE_KEY);

        $this->command?->info('Customer '.self::CUSTOMER_PHONE.', rider '.self::RIDER_PHONE.'. OTP codes: storage/logs/laravel.log');
    }
}

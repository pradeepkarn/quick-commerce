<?php

namespace Database\Seeders;

use App\Models\Rider;
use App\Models\Store;
use App\Models\User;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use App\Stores\Tenancy\MerchantScope;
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
 * - Rider    9000000002: platform pool, online, paid per order
 * - Rider    9000000004: Giftkidukan's own rider (orders from its stores set to own riders)
 *
 * With SMS_DRIVER=log the one-time code is written to storage/logs/laravel.log ("Login OTP for ...").
 */
class AppTestAccountsSeeder extends Seeder
{
    public const CUSTOMER_PHONE = '9000000003';

    public const SELLER_PHONE = '9000000001';

    public const RIDER_PHONE = '9000000002';

    /** Rides only for the Giftkidukan (Noida) merchant, for stores set to own riders. */
    public const MERCHANT_RIDER_PHONE = '9000000004';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('AppTestAccountsSeeder is for local testing only.');
        }

        User::query()->updateOrCreate(['phone' => self::CUSTOMER_PHONE], ['name' => 'Test Customer', 'is_active' => true, 'password' => Str::random(64)]);

        $store = Store::withoutGlobalScope(MerchantScope::class)->with('merchant')->find(OriginItemsSellersSeeder::FARIDABAD_STORE);
        $seller = $store?->merchant;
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

        $noida = Store::withoutGlobalScope(MerchantScope::class)->find(OriginItemsSellersSeeder::NOIDA_STORE);
        if ($noida !== null) {
            $merchantRiderUser = User::query()->updateOrCreate(['phone' => self::MERCHANT_RIDER_PHONE], ['name' => 'Store Rider', 'is_active' => true, 'password' => Str::random(64)]);
            $merchantRiderUser->forceFill(['phone_verified_at' => now()])->save();
            Rider::query()->updateOrCreate(
                ['user_id' => $merchantRiderUser->id],
                ['merchant_id' => $noida->merchant_id, 'name' => 'Store Rider', 'phone' => self::MERCHANT_RIDER_PHONE, 'vehicle_type' => 'bike', 'pay_type' => 'salary', 'is_online' => true, 'is_active' => true],
            );
        }

        // Cash on delivery on; online payment stays off until real Razorpay test keys are in .env
        PaymentSetting::query()->firstOrCreate([], ['cod_enabled' => true, 'online_enabled' => false, 'mode' => 'test', 'pending_expiry_minutes' => 30]);
        Cache::forget(PaymentSettingsService::CACHE_KEY);

        $this->command?->info('Customer '.self::CUSTOMER_PHONE.', rider '.self::RIDER_PHONE.'. OTP codes: storage/logs/laravel.log');
    }
}

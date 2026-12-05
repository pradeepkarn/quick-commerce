<?php

namespace Database\Seeders;

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Stores\Services\OpeningHours;
use App\Stores\Services\StoreProvisioning;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Seed the two approved demo sellers.
 *
 * Names, phones and the Faridabad address come from originitems.com's vendors table. Its records have no KYC,
 * so PAN, GSTIN, bank details, the login email and the PIN code are DEMO values: an admin must replace them
 * before real orders, since the GSTIN is printed on tax invoices. Running it again changes nothing.
 */
class OriginItemsSellersSeeder extends Seeder
{
    public const FARIDABAD_STORE = '01J00000000000000000000001';

    public const NOIDA_STORE = '01J00000000000000000000002';

    public function run(StoreProvisioning $stores): void
    {
        $sellers = [
            [
                'store_slug' => 'origin-items',
                'store_name' => 'Origin Items',
                'description' => 'Wooden and educational toys under the Khilauna brand.',
                'phone' => '8825137323',
                'email' => 'origin-items@seller.invalid',
                'store_id' => self::FARIDABAD_STORE,
                'location' => ['address_line1' => 'Ajay Nagar, Ismailpur', 'city' => 'Faridabad', 'state' => 'Haryana', 'postal_code' => '121003', 'lat' => 28.4089, 'lng' => 77.3178],
            ],
            [
                'store_slug' => 'giftkidukan',
                'store_name' => 'Giftkidukan',
                'description' => 'Groceries, daily essentials and home goods.',
                'phone' => '7011015205',
                'email' => 'giftkidukan@seller.invalid',
                'store_id' => self::NOIDA_STORE,
                'location' => ['address_line1' => 'Sector 18', 'city' => 'Noida', 'state' => 'Uttar Pradesh', 'postal_code' => '201301', 'lat' => 28.5355, 'lng' => 77.3910],
            ],
        ];

        foreach ($sellers as $seller) {
            $merchant = SellerProfile::query()->where('store_slug', $seller['store_slug'])->first();
            $user = $merchant === null ? User::firstOrCreate(['email' => $seller['email']], [
                'name' => $seller['store_name'],
                // Unusable until an admin sets the real email and the seller resets the password
                'password' => Hash::make(Str::random(40)),
                'email_verified_at' => now(),
                'is_active' => true,
            ]) : $merchant->user;

            $merchant ??= SellerProfile::create([
                'user_id' => $user->id,
                'store_name' => $seller['store_name'],
                'store_slug' => $seller['store_slug'],
                'legal_name' => $seller['store_name'],
                'business_type' => 'individual',
                'description' => $seller['description'],
                'support_email' => $seller['email'],
                'support_phone' => $seller['phone'],
                'pickup_address_line1' => 'Ajay Nagar, Ismailpur',
                'pickup_city' => 'Faridabad',
                'pickup_state' => 'Haryana',
                'pickup_postal_code' => '121003', // DEMO: confirm
                'pickup_country' => 'India',
                // DEMO KYC: replace in admin before real orders
                'pan' => 'AAAAA0000A',
                'gstin' => '06AAAAA0000A1Z0',
                'bank_account_holder' => $seller['store_name'],
                'bank_account_number' => '000000000000',
                'ifsc' => 'DEMO0000000',
                'status' => SellerStatus::Approved,
                'current_step' => 5,
                'submitted_at' => now(),
                'approved_at' => now(),
                'reviewed_at' => now(),
            ]);

            if ($merchant->status === SellerStatus::Approved
                && ! Store::withoutGlobalScope(MerchantScope::class)->whereKey($seller['store_id'])->exists()) {
                $stores->create($merchant, $seller['location'] + [
                    'name' => $seller['store_name'],
                    'delivery_radius_m' => 50000, // wide for local testing: all of Delhi NCR
                    'avg_prep_minutes' => 5,
                    'opening_hours' => OpeningHours::fromForm(array_fill_keys(OpeningHours::DAYS, '06:00-01:00')),
                    'is_open' => true,
                ], $seller['store_id']);
            }
        }
    }
}

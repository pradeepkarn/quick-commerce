<?php

namespace Database\Seeders;

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The two businesses that sold on originitems.com, as approved sellers here, ready for
 * `php artisan catalog-import:run originitems` (ORIGINITEMS_SELLER_1=origin-items, ORIGINITEMS_SELLER_4=giftkidukan).
 *
 * Names, phones and the Faridabad address come from originitems.com's vendors table. Its records have no KYC,
 * so PAN, GSTIN, bank details, the login email and the PIN code are DEMO values: an admin must replace them
 * before real orders, since the GSTIN is printed on tax invoices. Running it again changes nothing.
 */
class OriginItemsSellersSeeder extends Seeder
{
    public function run(): void
    {
        $sellers = [
            [
                'store_slug' => 'origin-items',
                'store_name' => 'Origin Items',
                'description' => 'Wooden and educational toys under the Khilauna brand.',
                'phone' => '8825137323',
                'email' => 'origin-items@seller.invalid',
            ],
            [
                'store_slug' => 'giftkidukan',
                'store_name' => 'Giftkidukan',
                'description' => 'LED table lamps, personalised name plates and desk accessories.',
                'phone' => '7011015205',
                'email' => 'giftkidukan@seller.invalid',
            ],
        ];

        foreach ($sellers as $seller) {
            if (SellerProfile::query()->where('store_slug', $seller['store_slug'])->exists()) {
                continue;
            }

            $user = User::firstOrCreate(['email' => $seller['email']], [
                'name' => $seller['store_name'],
                // Unusable until an admin sets the real email and the seller resets the password
                'password' => Hash::make(Str::random(40)),
                'email_verified_at' => now(),
                'is_active' => true,
            ]);

            SellerProfile::create([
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
        }
    }
}

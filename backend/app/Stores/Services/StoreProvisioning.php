<?php

namespace App\Stores\Services;

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Stores\Enums\StoreStaffRole;
use Illuminate\Support\Facades\DB;

class StoreProvisioning
{
    /** @param array<string, mixed> $settings Validated store settings. */
    public function create(SellerProfile $merchant, array $settings, ?string $id = null): Store
    {
        return DB::transaction(function () use ($merchant, $settings, $id): Store {
            $currentMerchant = SellerProfile::query()->lockForUpdate()->findOrFail($merchant->id);
            abort_unless($currentMerchant->status === SellerStatus::Approved, 403);

            $store = new Store($settings);
            $store->merchant()->associate($currentMerchant);
            if ($id !== null) {
                $store->id = $id;
            }
            $store->save();
            $store->staff()->create(['user_id' => $currentMerchant->user_id, 'role' => StoreStaffRole::Owner]);

            return $store->refresh();
        });
    }
}

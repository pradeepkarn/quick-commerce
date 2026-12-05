<?php

namespace App\Exports\Policies;

use App\Enums\SellerStatus;
use App\Exports\Models\Export;
use App\Models\User;

class ExportPolicy
{
    /**
     * A seller downloads only their own store's exports.
     */
    public function download(mixed $user, Export $export): bool
    {
        if (! $user instanceof User || ! $user->is_active || $export->seller_profile_id === null
            || $export->requested_by_type !== Export::REQUESTED_BY_USER || $export->requested_by_id !== $user->id) {
            return false;
        }

        $merchant = $user->sellerProfile;

        return $merchant?->id === $export->seller_profile_id
            && in_array($merchant->status, [SellerStatus::Approved, SellerStatus::Suspended], true);
    }
}

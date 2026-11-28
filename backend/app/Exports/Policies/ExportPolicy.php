<?php

namespace App\Exports\Policies;

use App\Exports\Models\Export;
use App\Models\User;

class ExportPolicy
{
    /**
     * A seller downloads only their own store's exports.
     */
    public function download(mixed $user, Export $export): bool
    {
        if (! $user instanceof User || $export->seller_profile_id === null) {
            return false;
        }

        return $user->sellerProfile?->id === $export->seller_profile_id;
    }
}

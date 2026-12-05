<?php

namespace App\Policies;

use App\Enums\SellerStatus;
use App\Models\Store;
use App\Models\User;

class StorePolicy
{
    public function create(User $user): bool
    {
        return $user->sellerProfile?->status === SellerStatus::Approved;
    }

    public function update(User $user, Store $store): bool
    {
        return $user->sellerProfile?->id === $store->merchant_id
            && $this->create($user)
            && $store->archived_at === null;
    }
}

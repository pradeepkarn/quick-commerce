<?php

namespace App\Stores\Access;

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Stores\Enums\StorePermission;
use App\Stores\Enums\StoreStaffRole;

/**
 * Who is acting for which merchant and store in this request, worked out from the account and its current
 * memberships each time, so a revoked membership stops working on the next request.
 */
final readonly class SellerAccess
{
    public function __construct(
        public User $user,
        public ?SellerProfile $merchant,
        public ?Store $store,
        public ?StoreStaffRole $role,
    ) {}

    public function isOwner(): bool
    {
        return $this->role === StoreStaffRole::Owner;
    }

    /** Only an approved merchant trades; the role then decides. */
    public function can(StorePermission $permission): bool
    {
        return $this->merchant?->status === SellerStatus::Approved
            && $this->role?->can($permission) === true;
    }
}

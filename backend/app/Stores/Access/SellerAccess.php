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

    /**
     * An approved merchant trades and the role decides. A suspended merchant's staff may only see and finish orders
     * already accepted: no new orders, catalogue, stock or staffing changes.
     */
    public function can(StorePermission $permission): bool
    {
        if ($this->role?->can($permission) !== true) {
            return false;
        }

        return match ($this->merchant?->status) {
            SellerStatus::Approved => true,
            SellerStatus::Suspended => in_array($permission, [StorePermission::ViewOrders, StorePermission::FulfilOrders], true),
            default => false,
        };
    }
}

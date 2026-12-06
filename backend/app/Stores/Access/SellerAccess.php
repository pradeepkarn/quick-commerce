<?php

namespace App\Stores\Access;

use App\Billing\Services\BillingAccess;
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

    /** What a merchant that may not sell (suspended, or plan lapsed) still does: finish orders, see its money. */
    public const READ_ONLY = [StorePermission::ViewOrders, StorePermission::FulfilOrders];

    /**
     * An approved merchant trades and the role decides. A suspended merchant's staff may only see and finish orders
     * already accepted: no new orders, catalogue, stock or staffing changes. A lapsed plan does the same, and the owner
     * keeps the money pages to pay and check payouts.
     */
    public function can(StorePermission $permission): bool
    {
        if ($this->role?->can($permission) !== true) {
            return false;
        }

        return match ($this->merchant?->status) {
            SellerStatus::Approved => $this->isServing()
                || in_array($permission, [...self::READ_ONLY, StorePermission::ManageFinance, StorePermission::ViewReports], true),
            SellerStatus::Suspended => in_array($permission, self::READ_ONLY, true),
            default => false,
        };
    }

    /** False when the merchant's plan lapsed or was cancelled (App\Billing). */
    public function isServing(): bool
    {
        return $this->merchant === null || app(BillingAccess::class)->isServing($this->merchant->id);
    }
}

<?php

namespace App\Stores\Access;

use App\Enums\SellerStatus;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The merchant owner (seller_profiles.user_id) has authority over every store of the merchant. Others work only in
 * stores where they hold a manager or picker membership. Owner rows in store_staff count only for that owner.
 */
final class SellerAccessResolver
{
    /**
     * Active stores of approved merchants this account may work in, by name, each with the account's role.
     *
     * @return Collection<int, array{store: Store, role: StoreStaffRole}>
     */
    public function stores(User $user): Collection
    {
        $owned = $user->sellerProfile?->status === SellerStatus::Approved
            ? Store::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $user->sellerProfile->id)
                ->whereNull('archived_at')->get()
                ->map(fn (Store $store) => ['store' => $store, 'role' => StoreStaffRole::Owner])
            : collect();

        $staffed = StoreStaff::withoutGlobalScope(MerchantScope::class)
            ->where('user_id', $user->id)
            ->whereIn('role', [StoreStaffRole::Manager->value, StoreStaffRole::Picker->value])
            ->with(['store' => fn ($store) => $store->withoutGlobalScope(MerchantScope::class)->with('merchant')])
            ->get()
            ->filter(fn (StoreStaff $member) => $member->store !== null && $member->store->archived_at === null
                && $member->store->merchant?->status === SellerStatus::Approved
                && $member->store->merchant_id !== $user->sellerProfile?->id)
            ->map(fn (StoreStaff $member) => ['store' => $member->store, 'role' => $member->role]);

        return $owned->concat($staffed)
            ->sortBy(fn (array $entry) => [$entry['store']->name, $entry['store']->id])
            ->values();
    }

    /** May this account sign in to the seller app at all? Each action is still checked on its own. */
    public function admissible(User $user): bool
    {
        return $user->isSeller() || $this->stores($user)->isNotEmpty();
    }

    /**
     * The access for this request. With a store selected, it must be one of the account's stores; without one, an
     * owner works for their own merchant (and its only store, if there is just one) and staff for their only store.
     * A selection that is not one of the account's gives no merchant, store or role, so every store action is refused.
     */
    public function resolve(User $user, ?string $selectedStoreId): SellerAccess
    {
        $stores = $this->stores($user);

        if ($selectedStoreId !== null && $selectedStoreId !== '') {
            $match = Str::isUlid($selectedStoreId) ? $stores->first(fn (array $e) => $e['store']->id === $selectedStoreId) : null;

            return $match ? $this->access($user, $match['store'], $match['role']) : new SellerAccess($user, null, null, null);
        }

        if ($user->isSeller()) {
            $own = $stores->filter(fn (array $e) => $e['role'] === StoreStaffRole::Owner);

            return new SellerAccess($user, $user->sellerProfile, $own->count() === 1 ? $own->first()['store'] : null, StoreStaffRole::Owner);
        }

        return $stores->count() === 1
            ? $this->access($user, $stores->first()['store'], $stores->first()['role'])
            : new SellerAccess($user, null, null, null);
    }

    private function access(User $user, Store $store, StoreStaffRole $role): SellerAccess
    {
        return new SellerAccess($user, $store->merchant()->withoutGlobalScopes()->first(), $store, $role);
    }
}

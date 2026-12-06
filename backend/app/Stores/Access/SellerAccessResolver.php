<?php

namespace App\Stores\Access;

use App\Enums\SellerStatus;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The merchant owner (seller_profiles.user_id) has authority over every store of the merchant. Others work only in
 * stores where they hold a manager or picker membership. Owner rows in store_staff count only for that owner.
 */
final class SellerAccessResolver
{
    public const SESSION_KEY = 'seller_store_id';

    /** Merchants whose stores can still be worked in: approved, or suspended (to finish accepted orders). */
    private const WORKING = [SellerStatus::Approved, SellerStatus::Suspended];

    /**
     * Active stores of approved or suspended merchants this account may work in, by name, each with the account's role.
     *
     * @return Collection<int, array{store: Store, role: StoreStaffRole}>
     */
    public function stores(User $user): Collection
    {
        $owned = in_array($user->sellerProfile?->status, self::WORKING, true)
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
                && in_array($member->store->merchant?->status, self::WORKING, true)
                && $member->store->merchant_id !== $user->sellerProfile?->id)
            ->map(fn (StoreStaff $member) => ['store' => $member->store, 'role' => $member->role]);

        return $owned->concat($staffed)
            ->sortBy(fn (array $entry) => [$entry['store']->name, $entry['store']->id])
            ->values();
    }

    /** May this account sign in to the seller app at all? Each action is still checked on its own. */
    public function admissible(User $user): bool
    {
        return $this->ownsWorkingMerchant($user) || $this->stores($user)->isNotEmpty();
    }

    /**
     * May sign in to the seller app: everyone admissible, plus merchant owners still applying (draft, pending or
     * rejected), who only see their onboarding status. Store actions still need admissible access and a permission.
     */
    public function canSignIn(User $user): bool
    {
        return $user->sellerProfile !== null || $this->admissible($user);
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

        // The owner always acts for their own merchant (drafts and applicants too, for onboarding); what they may do
        // still depends on its status
        if ($user->sellerProfile !== null) {
            $own = $stores->filter(fn (array $e) => $e['role'] === StoreStaffRole::Owner);

            return new SellerAccess($user, $user->sellerProfile, $own->count() === 1 ? $own->first()['store'] : null, StoreStaffRole::Owner);
        }

        return $stores->count() === 1
            ? $this->access($user, $stores->first()['store'], $stores->first()['role'])
            : new SellerAccess($user, null, null, null);
    }

    /**
     * Web panel: the store kept in the session, checked again on every request. A selection that is no longer the
     * account's (membership removed, store archived) is dropped and the default applies.
     */
    public function resolveForSession(User $user, Session $session): SellerAccess
    {
        $selected = $session->get(self::SESSION_KEY);
        $access = $this->resolve($user, is_string($selected) ? $selected : null);
        if (is_string($selected) && $access->store?->id !== $selected) {
            $session->forget(self::SESSION_KEY);
            $access = $this->resolve($user, null);
        }

        return $access;
    }

    /** Web panel: remember the store to work in. False when it isn't one of the account's stores. */
    public function select(User $user, Session $session, string $storeId): bool
    {
        if (! $this->stores($user)->contains(fn (array $e) => $e['store']->id === $storeId)) {
            return false;
        }
        $session->put(self::SESSION_KEY, $storeId);

        return true;
    }

    private function ownsWorkingMerchant(User $user): bool
    {
        return in_array($user->sellerProfile?->status, self::WORKING, true);
    }

    private function access(User $user, Store $store, StoreStaffRole $role): SellerAccess
    {
        return new SellerAccess($user, $store->merchant()->withoutGlobalScopes()->first(), $store, $role);
    }
}

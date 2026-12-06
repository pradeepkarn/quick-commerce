<?php

namespace App\Billing\Services;

use App\Billing\Enums\PlanLimit;
use App\Billing\Exceptions\PlanLimitReached;
use App\Billing\Models\MerchantSubscription;
use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\Rider;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Stores\Enums\StoreStaffRole;
use Illuminate\Support\Collection;

/**
 * The limits of a merchant's plan. Checked when something is added (stores, active listings, staff, riders); what a
 * merchant already has keeps working after a downgrade. A merchant without a subscription has no limits.
 */
class PlanLimits
{
    public function __construct(private readonly BillingService $billing) {}

    public function allowed(int $merchantId, PlanLimit $limit): ?int
    {
        return $this->billing->current($merchantId)?->limit($limit);
    }

    public function usage(int $merchantId, PlanLimit $limit, ?string $storeId = null): int
    {
        return match ($limit) {
            PlanLimit::Stores => Store::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)->whereNull('archived_at')->count(),
            PlanLimit::ListingsPerStore => $storeId === null
                ? (int) Listing::query()->withoutGlobalScopes()->where('seller_profile_id', $merchantId)->where('status', ListingStatus::Active)
                    ->selectRaw('count(*) as c')->groupBy('store_id')->orderByDesc('c')->value('c')
                : Listing::query()->withoutGlobalScopes()->where('store_id', $storeId)->where('status', ListingStatus::Active)->count(),
            PlanLimit::Staff => $this->staffUserIds($merchantId)->count(),
            PlanLimit::Riders => Rider::query()->where('merchant_id', $merchantId)->where('is_active', true)->count(),
        };
    }

    /**
     * @param  string|null  $storeId  the store, for listings
     * @param  int|null  $userId  the person being added, for staff (already on another store of the merchant: no change)
     *
     * @throws PlanLimitReached
     */
    public function assertCanAdd(int $merchantId, PlanLimit $limit, ?string $storeId = null, ?int $userId = null): void
    {
        $subscription = $this->billing->current($merchantId);
        $allowed = $subscription?->limit($limit);
        if ($subscription === null || $allowed === null) {
            return;
        }

        if ($limit === PlanLimit::Staff && $userId !== null && $this->staffUserIds($merchantId)->contains($userId)) {
            return;
        }

        if ($this->usage($merchantId, $limit, $storeId) >= $allowed) {
            throw PlanLimitReached::for($limit, $allowed, $subscription->planName());
        }
    }

    /**
     * Each limit with what is used, for the billing pages ("2 of 3 stores").
     *
     * @return list<array{limit: PlanLimit, used: int, allowed: int|null}>
     */
    public function summary(int $merchantId, ?MerchantSubscription $subscription = null): array
    {
        $subscription ??= $this->billing->current($merchantId);

        return array_map(fn (PlanLimit $limit) => [
            'limit' => $limit,
            'used' => $this->usage($merchantId, $limit),
            'allowed' => $subscription?->limit($limit),
        ], PlanLimit::cases());
    }

    /** @return Collection<int, int> */
    private function staffUserIds(int $merchantId): Collection
    {
        return StoreStaff::query()
            ->whereIn('store_id', Store::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)->select('id'))
            ->where('role', '!=', StoreStaffRole::Owner->value)
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id);
    }
}

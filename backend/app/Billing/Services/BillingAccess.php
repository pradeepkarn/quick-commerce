<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\MerchantSubscription;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a merchant may sell: everyone except a lapsed (unpaid after the grace days) or cancelled subscription.
 * A merchant with no subscription is serving (automatic trials switched off in admin).
 */
class BillingAccess
{
    public const NOT_SERVING = [SubscriptionStatus::Lapsed->value, SubscriptionStatus::Cancelled->value];

    public function isServing(int $merchantId): bool
    {
        return ! MerchantSubscription::query()->where('merchant_id', $merchantId)->whereNull('ended_at')
            ->whereIn('status', self::NOT_SERVING)->exists();
    }

    /**
     * Limits a query on seller_profiles (or a relation to it) to merchants that are serving.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $merchants
     * @return Builder<TModel>
     */
    public static function onlyServing(Builder $merchants): Builder
    {
        return $merchants->whereNotExists(fn ($q) => $q->selectRaw('1')->from('merchant_subscriptions')
            ->whereColumn('merchant_subscriptions.merchant_id', 'seller_profiles.id')
            ->whereNull('merchant_subscriptions.ended_at')
            ->whereIn('merchant_subscriptions.status', self::NOT_SERVING));
    }
}

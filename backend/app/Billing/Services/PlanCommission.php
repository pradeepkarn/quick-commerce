<?php

namespace App\Billing\Services;

use App\Billing\Models\MerchantSubscription;
use App\Fees\Contracts\CommissionRateOverrideInterface;
use DateTimeInterface;

/**
 * A plan's commission rate for the merchant's orders, from the subscription that was current when the order was
 * placed (so changing plans never changes past orders). Null: the fee schedule's rate.
 */
class PlanCommission implements CommissionRateOverrideInterface
{
    public function commissionBpsFor(int $merchantId, DateTimeInterface $at): ?int
    {
        $subscription = MerchantSubscription::query()
            ->where('merchant_id', $merchantId)
            ->where('created_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $at))
            ->latest('created_at')
            ->first();
        $bps = $subscription?->plan_snapshot['commission_bps'] ?? null;

        return $bps === null ? null : (int) $bps;
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingService;
use App\Billing\Services\PlanLimits;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner only (route permission): the plan, trial and usage, read-only. Billing is managed on the website. */
class BillingController
{
    public function __invoke(Request $request, BillingService $billing, PlanLimits $limits): JsonResponse
    {
        $merchant = MerchantContext::access($request)?->merchant;
        abort_unless($merchant !== null, 403);

        $sub = $billing->current($merchant->id);

        return response()->json(['data' => [
            'plan' => $sub === null ? null : [
                'name' => $sub->planName(),
                'status' => $sub->status->value,
                'statusLabel' => $sub->status->label(),
                'monthlyPrice' => (int) ($sub->plan_snapshot['monthly_price_paise'] ?? 0),
                'trialEndsAt' => $sub->status === SubscriptionStatus::Trialing ? $sub->trial_ends_at?->toIso8601String() : null,
                'paidUntil' => $sub->status === SubscriptionStatus::Active ? $sub->current_period_end?->toIso8601String() : null,
                'graceEndsAt' => $sub->status === SubscriptionStatus::PastDue ? $sub->grace_ends_at?->toIso8601String() : null,
                'sellingPaused' => ! $sub->status->isServing(),
            ],
            'usage' => array_map(fn (array $row) => [
                'key' => $row['limit']->value,
                'label' => $row['limit']->label(),
                'used' => $row['used'],
                'allowed' => $row['allowed'],
            ], $limits->summary($merchant->id, $sub)),
        ]]);
    }
}

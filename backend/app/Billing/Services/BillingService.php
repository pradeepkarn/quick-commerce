<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Models\SubscriptionEvent;
use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\SellerProfile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Merchant plans over time: trials, admin-assigned plans and trial extensions. Razorpay payments arrive in Phase 2.
 */
class BillingService
{
    public function __construct(private readonly SubscriptionInvoiceService $invoices) {}

    public function current(int $merchantId): ?MerchantSubscription
    {
        return MerchantSubscription::query()->where('merchant_id', $merchantId)->whereNull('ended_at')->latest()->first();
    }

    /**
     * The free trial an approved merchant starts with (admin billing settings: plan and length). Does nothing when the
     * merchant already has a plan, or no trial plan is set.
     */
    public function startTrial(SellerProfile $merchant, ?Admin $admin = null): ?MerchantSubscription
    {
        $existing = $this->current($merchant->id);
        if ($existing !== null) {
            return $existing;
        }

        $settings = BillingSetting::current();
        $plan = $settings->trialPlan;
        if ($plan === null) {
            return null;
        }

        return DB::transaction(function () use ($merchant, $plan, $settings, $admin) {
            $ends = now()->addDays($settings->trial_days);
            $subscription = MerchantSubscription::query()->create([
                'merchant_id' => $merchant->id,
                'plan_id' => $plan->id,
                'plan_snapshot' => $plan->snapshot(),
                'status' => SubscriptionStatus::Trialing,
                'billing' => BillingMethod::Manual,
                'trial_ends_at' => $ends,
                'current_period_start' => now(),
                'current_period_end' => $ends,
            ]);
            $this->record($subscription, 'trial.started', null, $admin, null, ['days' => $settings->trial_days]);

            return $subscription;
        });
    }

    /** The trial on KYC approval, when switched on in admin billing settings. */
    public function onApproved(SellerProfile $merchant, ?Admin $admin = null): ?MerchantSubscription
    {
        return BillingSetting::current()->auto_trial ? $this->startTrial($merchant, $admin) : null;
    }

    /**
     * An admin puts the merchant on a plan without Razorpay: complimentary (free, never lapses), paid manually for a
     * number of months, or a trial of that plan. The current subscription ends and history is kept.
     */
    public function assign(SellerProfile $merchant, Plan $plan, SubscriptionStatus $status, Admin $admin, ?string $note = null, int $months = 1, ?string $paymentReference = null): MerchantSubscription
    {
        if (! in_array($status, [SubscriptionStatus::Complimentary, SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            throw new InvalidArgumentException('Assign a plan as complimentary, paid (active) or trial.');
        }

        $subscription = DB::transaction(function () use ($merchant, $plan, $status, $admin, $note, $months) {
            $previous = $this->current($merchant->id);
            $previous?->update(['ended_at' => now()]);

            $periodEnd = match ($status) {
                SubscriptionStatus::Complimentary => null,
                SubscriptionStatus::Trialing => now()->addDays(BillingSetting::current()->trial_days),
                default => now()->addMonthsNoOverflow(max(1, $months)),
            };

            $subscription = MerchantSubscription::query()->create([
                'merchant_id' => $merchant->id,
                'plan_id' => $plan->id,
                'plan_snapshot' => $plan->snapshot(),
                'status' => $status,
                'billing' => BillingMethod::Manual,
                'trial_ends_at' => $status === SubscriptionStatus::Trialing ? $periodEnd : null,
                'current_period_start' => now(),
                'current_period_end' => $periodEnd,
            ]);
            $this->record($subscription, 'plan.assigned', $previous?->status, $admin, $note, ['plan' => $plan->code, 'months' => $status === SubscriptionStatus::Active ? $months : null]);

            return $subscription;
        });

        // Paid outside Razorpay: the GST invoice for the months paid
        if ($status === SubscriptionStatus::Active && $plan->monthly_price_paise > 0) {
            $this->invoices->issue($subscription, $plan->grossMonthlyPaise() * max(1, $months), null, $paymentReference ?: $note,
                $subscription->current_period_start, $subscription->current_period_end);
        }

        return $subscription;
    }

    public function extendTrial(MerchantSubscription $subscription, int $days, Admin $admin, ?string $note = null): MerchantSubscription
    {
        if ($subscription->status !== SubscriptionStatus::Trialing || $subscription->trial_ends_at === null) {
            throw new InvalidArgumentException('Only a running trial can be extended.');
        }

        $ends = $subscription->trial_ends_at->copy()->addDays($days);
        $subscription->update(['trial_ends_at' => $ends, 'current_period_end' => $ends]);
        $this->record($subscription, 'trial.extended', SubscriptionStatus::Trialing, $admin, $note, ['days' => $days, 'ends' => $ends->toIso8601String()]);

        return $subscription;
    }

    /** Trials for approved merchants that have no plan yet (first deploy of billing). Returns how many started. */
    public function startMissingTrials(): int
    {
        $started = 0;
        SellerProfile::query()
            ->whereIn('status', [SellerStatus::Approved, SellerStatus::Suspended])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('merchant_subscriptions')
                ->whereColumn('merchant_subscriptions.merchant_id', 'seller_profiles.id')->whereNull('ended_at'))
            ->each(function (SellerProfile $merchant) use (&$started) {
                if ($this->startTrial($merchant) !== null) {
                    $started++;
                }
            });

        return $started;
    }

    /** @param array<string, mixed>|null $data */
    private function record(MerchantSubscription $subscription, string $type, ?SubscriptionStatus $from, ?Admin $admin, ?string $note, ?array $data = null): void
    {
        SubscriptionEvent::query()->create([
            'merchant_id' => $subscription->merchant_id,
            'merchant_subscription_id' => $subscription->id,
            'type' => $type,
            'from_status' => $from?->value,
            'to_status' => $subscription->status->value,
            'admin_id' => $admin?->id,
            'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            'data' => $data,
        ]);
    }
}

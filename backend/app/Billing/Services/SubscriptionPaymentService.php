<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Models\SubscriptionCheckout;
use App\Billing\Models\SubscriptionEvent;
use App\Billing\Models\SubscriptionInvoice;
use App\Billing\Razorpay\RazorpaySubscriptionsClient;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Payments\Contracts\SubscriptionWebhookHandlerInterface;
use App\Payments\Enums\PaymentMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Paying for a plan with Razorpay Subscriptions: the owner approves a UPI AutoPay or card mandate once in Checkout,
 * Razorpay charges every month, and each charge gets a GST invoice. Webhooks drive the state; a nightly reconcile
 * catches any that were missed.
 */
class SubscriptionPaymentService implements SubscriptionWebhookHandlerInterface
{
    public function __construct(
        private readonly RazorpaySubscriptionsClient $razorpay,
        private readonly BillingService $billing,
        private readonly SubscriptionInvoiceService $invoices,
    ) {}

    public function available(): bool
    {
        return $this->razorpay->isConfigured();
    }

    /**
     * Makes the Razorpay subscription for the chosen plan. The first charge waits for the end of a running trial, or of
     * the month already paid when changing plans; otherwise it is taken in Checkout.
     */
    public function startCheckout(SellerProfile $merchant, Plan $plan): SubscriptionCheckout
    {
        if (! $plan->is_active || ! $plan->is_public) {
            throw new DomainException('This plan is not available. Choose another plan.');
        }
        if ($plan->monthly_price_paise < 100) {
            throw new DomainException('This plan is free. Ask support to put you on it.');
        }
        if (! $this->available()) {
            throw new DomainException('Online payment is not set up yet. Please contact support.');
        }

        $mode = $this->razorpay->mode();
        $current = $this->billing->current($merchant->id);
        $startsAt = match (true) {
            $current?->status === SubscriptionStatus::Trialing && $current->trial_ends_at?->isFuture() => $current->trial_ends_at,
            $current?->status === SubscriptionStatus::Active && $current->current_period_end?->isFuture() => $current->current_period_end,
            default => null,
        };

        $subscription = $this->razorpay->createSubscription($mode, $this->razorpayPlanId($plan, $mode), (int) config('billing.razorpay_total_count', 120),
            $startsAt?->getTimestamp(), ['merchant_id' => (string) $merchant->id, 'plan' => $plan->code]);

        $checkout = SubscriptionCheckout::query()->create([
            'merchant_id' => $merchant->id,
            'plan_id' => $plan->id,
            'razorpay_subscription_id' => (string) $subscription['id'],
            'razorpay_mode' => $mode->value,
            'starts_at' => $startsAt,
            'status' => SubscriptionCheckout::CREATED,
        ]);
        $this->record($merchant->id, $current?->id, 'checkout.started', null, null, ['plan' => $plan->code, 'razorpay_subscription_id' => $checkout->razorpay_subscription_id]);

        return $checkout;
    }

    /**
     * What Razorpay Checkout needs to open for this subscription.
     *
     * @return array<string, mixed>
     */
    public function checkoutOptions(SubscriptionCheckout $checkout, SellerProfile $merchant): array
    {
        $user = $merchant->user;

        return [
            'key' => $this->razorpay->keyId(PaymentMode::from($checkout->razorpay_mode)),
            'subscription_id' => $checkout->razorpay_subscription_id,
            'name' => brand_name(),
            'description' => $checkout->plan->name.' plan',
            'prefill' => array_filter(['name' => $user->name, 'email' => $user->email, 'contact' => $user->phone]),
            'notes' => ['merchant_id' => (string) $merchant->id],
        ];
    }

    /** Checkout's success callback: checks Razorpay's signature, then switches the merchant to the plan. */
    public function confirm(SellerProfile $merchant, string $paymentId, string $subscriptionId, string $signature): MerchantSubscription
    {
        $checkout = SubscriptionCheckout::query()->where('merchant_id', $merchant->id)->where('razorpay_subscription_id', $subscriptionId)->first();
        if ($checkout === null || ! $this->razorpay->verifyCheckout(PaymentMode::from($checkout->razorpay_mode), $paymentId, $subscriptionId, $signature)) {
            throw new DomainException('We could not confirm this payment. If money was taken, it will show here shortly.');
        }

        return $this->activate($checkout);
    }

    /** The mandate is approved: the merchant moves to the new plan now (limits at once), keeping a running trial. */
    public function activate(SubscriptionCheckout $checkout): MerchantSubscription
    {
        $toCancel = null;
        $subscription = DB::transaction(function () use ($checkout, &$toCancel) {
            /** @var SubscriptionCheckout $locked */
            $locked = SubscriptionCheckout::query()->whereKey($checkout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === SubscriptionCheckout::AUTHENTICATED) {
                return MerchantSubscription::query()->where('razorpay_subscription_id', $locked->razorpay_subscription_id)->firstOrFail();
            }

            $current = $this->billing->current($locked->merchant_id);
            $plan = $locked->plan;
            $trialEnds = $current?->status === SubscriptionStatus::Trialing && $current->trial_ends_at?->isFuture() ? $current->trial_ends_at : null;
            [$status, $start, $end] = match (true) {
                $trialEnds !== null => [SubscriptionStatus::Trialing, now(), $trialEnds],
                $locked->starts_at?->isFuture() === true => [SubscriptionStatus::Active, $current !== null && $current->current_period_start !== null ? $current->current_period_start : now(), $locked->starts_at],
                default => [SubscriptionStatus::Active, now(), now()->addMonthNoOverflow()],
            };

            if ($current?->billing === BillingMethod::Razorpay && $current->razorpay_subscription_id !== null
                && $current->razorpay_subscription_id !== $locked->razorpay_subscription_id && ! $current->cancel_at_period_end) {
                $toCancel = $current;
            }
            $current?->update(['ended_at' => now()]);

            $new = MerchantSubscription::query()->create([
                'merchant_id' => $locked->merchant_id,
                'plan_id' => $plan->id,
                'plan_snapshot' => $plan->snapshot(),
                'status' => $status,
                'billing' => BillingMethod::Razorpay,
                'trial_ends_at' => $trialEnds,
                'current_period_start' => $start,
                'current_period_end' => $end,
                'razorpay_subscription_id' => $locked->razorpay_subscription_id,
                'razorpay_mode' => $locked->razorpay_mode,
            ]);
            $locked->update(['status' => SubscriptionCheckout::AUTHENTICATED, 'authenticated_at' => now()]);
            $this->record($new->merchant_id, $new->id, 'mandate.approved', $current?->status, $new->status, ['plan' => $plan->code]);

            return $new;
        });

        // The old monthly charge stops at the end of what is already paid (the new one starts from there); an unpaid one
        // stops at once, since the new mandate pays from today
        if ($toCancel !== null) {
            $this->cancelAtRazorpay($toCancel, in_array($toCancel->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true), 'plan.changed');
        }

        return $subscription;
    }

    /** The owner (or an admin) stops the subscription, by default at the end of the paid month. */
    public function cancel(SellerProfile $merchant, bool $atPeriodEnd = true, ?Admin $admin = null, ?string $note = null): MerchantSubscription
    {
        $current = $this->billing->current($merchant->id);
        if ($current === null || $current->billing !== BillingMethod::Razorpay || $current->razorpay_subscription_id === null) {
            throw new DomainException('There is no online subscription to cancel.');
        }

        $this->razorpay->cancel(PaymentMode::from((string) $current->razorpay_mode), $current->razorpay_subscription_id, $atPeriodEnd);
        $from = $current->status;
        $current->update($atPeriodEnd ? ['cancel_at_period_end' => true] : ['status' => SubscriptionStatus::Cancelled, 'cancel_at_period_end' => false]);
        $this->record($current->merchant_id, $current->id, $atPeriodEnd ? 'cancel.scheduled' : 'cancelled', $from, $current->status, null, $admin, $note);

        return $current;
    }

    public function handleSubscriptionEvent(string $type, array $payload): bool
    {
        $entity = $payload['payload']['subscription']['entity'] ?? null;
        if (! is_array($entity) || ! isset($entity['id'])) {
            return false;
        }
        $razorpayId = (string) $entity['id'];

        $checkout = SubscriptionCheckout::query()->where('razorpay_subscription_id', $razorpayId)->first();
        if ($checkout !== null && $checkout->status === SubscriptionCheckout::CREATED && in_array($type, ['subscription.authenticated', 'subscription.activated', 'subscription.charged'], true)) {
            $this->activate($checkout);
        }

        $row = MerchantSubscription::query()->where('razorpay_subscription_id', $razorpayId)->first();
        if ($row === null) {
            return $checkout !== null;
        }

        $payment = $payload['payload']['payment']['entity'] ?? null;
        $this->apply($row, $type, $entity, is_array($payment) ? $payment : null);

        return true;
    }

    /**
     * Fixes anything a missed webhook left behind: unconfirmed checkouts, statuses and charges without an invoice.
     * Returns how many changes it made.
     */
    public function reconcile(): int
    {
        $fixed = 0;
        $checkouts = SubscriptionCheckout::query()->where('status', SubscriptionCheckout::CREATED)->where('created_at', '>=', now()->subDays(3))->get();
        foreach ($checkouts as $checkout) {
            try {
                $remote = $this->razorpay->fetchSubscription(PaymentMode::from($checkout->razorpay_mode), $checkout->razorpay_subscription_id);
                if (in_array($remote['status'] ?? '', ['authenticated', 'active'], true)) {
                    $this->activate($checkout);
                    $fixed++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        $rows = MerchantSubscription::query()->whereNull('ended_at')->where('billing', BillingMethod::Razorpay)
            ->whereNotNull('razorpay_subscription_id')->where('status', '!=', SubscriptionStatus::Cancelled)->get();
        foreach ($rows as $row) {
            try {
                $mode = PaymentMode::from((string) $row->razorpay_mode);
                $remote = $this->razorpay->fetchSubscription($mode, (string) $row->razorpay_subscription_id);
                foreach ($this->razorpay->invoices($mode, (string) $row->razorpay_subscription_id) as $invoice) {
                    $paymentId = $invoice['payment_id'] ?? null;
                    if (($invoice['status'] ?? '') === 'paid' && is_string($paymentId) && ! SubscriptionInvoice::query()->where('razorpay_payment_id', $paymentId)->exists()) {
                        $this->apply($row, 'subscription.charged', $remote + [
                            'current_start' => $invoice['billing_start'] ?? null, 'current_end' => $invoice['billing_end'] ?? null,
                        ], ['id' => $paymentId, 'amount' => (int) ($invoice['amount_paid'] ?? $invoice['amount'] ?? 0)]);
                        $fixed++;
                    }
                }
                $before = $row->status;
                $this->apply($row->refresh(), match ((string) ($remote['status'] ?? '')) {
                    'pending', 'halted' => 'subscription.pending',
                    'cancelled', 'completed', 'expired' => 'subscription.cancelled',
                    'active' => 'subscription.activated',
                    default => 'subscription.updated',
                }, $remote, null);
                if ($row->refresh()->status !== $before) {
                    $fixed++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $fixed;
    }

    /**
     * @param  array<string, mixed>  $entity  the Razorpay subscription
     * @param  array<string, mixed>|null  $payment  the payment, for "charged"
     */
    private function apply(MerchantSubscription $row, string $type, array $entity, ?array $payment): void
    {
        $from = $row->status;
        $isCurrent = $row->ended_at === null;
        $time = fn ($v) => is_numeric($v) ? CarbonImmutable::createFromTimestamp((int) $v) : null;

        switch ($type) {
            case 'subscription.charged':
                if ($payment === null || ! isset($payment['id'])) {
                    return;
                }
                $start = $time($entity['current_start'] ?? null);
                $end = $time($entity['current_end'] ?? null);
                if ($isCurrent) {
                    $row->update([
                        'status' => $row->status === SubscriptionStatus::Cancelled ? SubscriptionStatus::Cancelled : SubscriptionStatus::Active,
                        'trial_ends_at' => null,
                        'grace_ends_at' => null,
                        'current_period_start' => $start ?? $row->current_period_start,
                        'current_period_end' => $end ?? $row->current_period_end,
                    ]);
                }
                $invoice = $this->invoices->issue($row, (int) ($payment['amount'] ?? 0), (string) $payment['id'], null, $start, $end);
                $this->record($row->merchant_id, $row->id, 'payment.charged', $from, $row->status, ['payment' => $payment['id'], 'invoice' => $invoice->number, 'amount' => $invoice->total_paise]);

                return;

            case 'subscription.pending':
            case 'subscription.halted':
            case 'subscription.paused':
                if ($isCurrent && in_array($row->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue], true)) {
                    $row->update([
                        'status' => SubscriptionStatus::PastDue,
                        'grace_ends_at' => $row->grace_ends_at ?? now()->addDays(BillingSetting::current()->grace_days),
                    ]);
                    if ($from !== $row->status) {
                        $this->record($row->merchant_id, $row->id, 'payment.failed', $from, $row->status, ['event' => $type]);
                    }
                }

                return;

            case 'subscription.activated':
            case 'subscription.resumed':
                if ($isCurrent && in_array($row->status, [SubscriptionStatus::PastDue, SubscriptionStatus::Lapsed], true)) {
                    $row->update(['status' => SubscriptionStatus::Active, 'grace_ends_at' => null]);
                    $this->record($row->merchant_id, $row->id, 'reactivated', $from, $row->status, ['event' => $type]);
                }

                return;

            case 'subscription.cancelled':
            case 'subscription.completed':
                if ($isCurrent && $row->status !== SubscriptionStatus::Cancelled) {
                    $row->update(['status' => SubscriptionStatus::Cancelled]);
                    $this->record($row->merchant_id, $row->id, 'cancelled', $from, $row->status, ['event' => $type]);
                }

                return;
        }
    }

    private function razorpayPlanId(Plan $plan, PaymentMode $mode): string
    {
        $column = $mode === PaymentMode::Live ? 'razorpay_plan_id_live' : 'razorpay_plan_id_test';
        $existing = $plan->getAttribute($column);
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $id = $this->razorpay->createPlan($mode, brand_name().' '.$plan->name, $plan->grossMonthlyPaise(),
            $plan->name.' plan: ₹'.number_format($plan->monthly_price_paise / 100, 2).' + GST per month');
        $plan->forceFill([$column => $id])->saveQuietly();

        return $id;
    }

    private function cancelAtRazorpay(MerchantSubscription $row, bool $atCycleEnd, string $reason): void
    {
        try {
            $this->razorpay->cancel(PaymentMode::from((string) $row->razorpay_mode), (string) $row->razorpay_subscription_id, $atCycleEnd);
            $this->record($row->merchant_id, $row->id, 'old_subscription.cancelled', null, null, ['reason' => $reason]);
        } catch (Throwable $e) {
            report($e);
            $this->record($row->merchant_id, $row->id, 'old_subscription.cancel_failed', null, null, ['reason' => $reason, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** @param array<string, mixed>|null $data */
    private function record(int $merchantId, ?string $subscriptionId, string $type, ?SubscriptionStatus $from, ?SubscriptionStatus $to, ?array $data = null, ?Admin $admin = null, ?string $note = null): void
    {
        SubscriptionEvent::query()->create([
            'merchant_id' => $merchantId,
            'merchant_subscription_id' => $subscriptionId,
            'type' => $type,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'admin_id' => $admin?->id,
            'note' => $note,
            'data' => $data,
        ]);
    }
}

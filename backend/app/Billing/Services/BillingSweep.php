<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Mail\BillingNotice;
use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\SubscriptionEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Runs every hour (billing:sweep): trials and manually paid months that ran out become "payment due" with the grace
 * days from admin settings; when the grace ends, selling pauses (lapsed). Sends the reminders on the way, once each.
 * Razorpay subscriptions are moved by its webhooks; this only catches the ones it never reports on.
 */
class BillingSweep
{
    /** @return array{past_due: int, lapsed: int, cancelled: int, reminders: int} */
    public function run(): array
    {
        $counts = ['past_due' => 0, 'lapsed' => 0, 'cancelled' => 0, 'reminders' => 0];
        $grace = BillingSetting::current()->grace_days;
        $current = fn () => MerchantSubscription::query()->whereNull('ended_at');

        // Trial over: no mandate yet (manual), or Razorpay never charged a day after the trial
        $current()->where('status', SubscriptionStatus::Trialing)->whereNotNull('trial_ends_at')
            ->where(fn ($q) => $q->where(fn ($m) => $m->where('billing', BillingMethod::Manual)->where('trial_ends_at', '<=', now()))
                ->orWhere(fn ($r) => $r->where('billing', BillingMethod::Razorpay)->where('trial_ends_at', '<=', now()->subDay())))
            ->each(function (MerchantSubscription $s) use ($grace, &$counts) {
                $this->pastDue($s, $s->trial_ends_at->copy()->addDays($grace), 'trial.ended', 'trial_ended') && $counts['past_due']++;
            });

        // A paid month that ran out: manual right away, Razorpay after two days without a charge
        $current()->where('status', SubscriptionStatus::Active)->whereNotNull('current_period_end')->where('cancel_at_period_end', false)
            ->where(fn ($q) => $q->where(fn ($m) => $m->where('billing', BillingMethod::Manual)->where('current_period_end', '<=', now()))
                ->orWhere(fn ($r) => $r->where('billing', BillingMethod::Razorpay)->where('current_period_end', '<=', now()->subDays(2))))
            ->each(function (MerchantSubscription $s) use ($grace, &$counts) {
                $this->pastDue($s, $s->current_period_end->copy()->addDays($grace), 'period.ended', 'payment_due') && $counts['past_due']++;
            });

        // Cancelled by the owner: ends with the paid month
        $current()->where('cancel_at_period_end', true)->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])
            ->where('current_period_end', '<=', now())
            ->each(function (MerchantSubscription $s) use (&$counts) {
                $this->move($s, SubscriptionStatus::Cancelled, 'cancelled', ['grace_ends_at' => null]);
                $this->notify($s, 'cancelled');
                $counts['cancelled']++;
            });

        // Grace over: selling pauses
        $current()->where('status', SubscriptionStatus::PastDue)->whereNotNull('grace_ends_at')->where('grace_ends_at', '<=', now())
            ->each(function (MerchantSubscription $s) use (&$counts) {
                $this->move($s, SubscriptionStatus::Lapsed, 'lapsed');
                $this->notify($s, 'lapsed');
                $counts['lapsed']++;
            });

        // Reminders, once each: trial ends in 3 days (when no mandate yet), grace ends within a day
        $current()->where('status', SubscriptionStatus::Trialing)->where('billing', BillingMethod::Manual)
            ->whereBetween('trial_ends_at', [now(), now()->addDays(3)])
            ->each(function (MerchantSubscription $s) use (&$counts) {
                $this->remindOnce($s, 'trial_ending') && $counts['reminders']++;
            });
        $current()->where('status', SubscriptionStatus::PastDue)->whereBetween('grace_ends_at', [now(), now()->addDay()])
            ->each(function (MerchantSubscription $s) use (&$counts) {
                $this->remindOnce($s, 'grace_ending') && $counts['reminders']++;
            });

        return $counts;
    }

    private function pastDue(MerchantSubscription $s, CarbonInterface $graceEnds, string $event, string $notice): bool
    {
        // Never earlier than now: a trial found late still gets at least a day
        $graceEnds = $graceEnds->isPast() ? now()->addDay() : $graceEnds;
        $this->move($s, SubscriptionStatus::PastDue, $event, ['grace_ends_at' => $graceEnds]);
        $this->notify($s, $notice);

        return true;
    }

    /** @param array<string, mixed> $extra */
    private function move(MerchantSubscription $s, SubscriptionStatus $to, string $event, array $extra = []): void
    {
        $from = $s->status;
        DB::transaction(function () use ($s, $to, $event, $extra, $from) {
            $s->update(['status' => $to] + $extra);
            SubscriptionEvent::query()->create([
                'merchant_id' => $s->merchant_id, 'merchant_subscription_id' => $s->id, 'type' => $event,
                'from_status' => $from->value, 'to_status' => $to->value,
                'data' => isset($extra['grace_ends_at']) ? ['grace_ends_at' => $extra['grace_ends_at']->toIso8601String()] : null,
            ]);
        });
    }

    private function remindOnce(MerchantSubscription $s, string $kind): bool
    {
        $type = 'reminder.'.$kind;
        if (SubscriptionEvent::query()->where('merchant_subscription_id', $s->id)->where('type', $type)->exists()) {
            return false;
        }
        SubscriptionEvent::query()->create(['merchant_id' => $s->merchant_id, 'merchant_subscription_id' => $s->id, 'type' => $type]);
        $this->notify($s, $kind);

        return true;
    }

    private function notify(MerchantSubscription $s, string $kind): void
    {
        $email = $s->merchant->user->email;
        if (is_string($email) && $email !== '' && ! str_starts_with($email, 'deleted+')) {
            Mail::to($email)->queue(new BillingNotice($s, $kind));
        }
    }
}

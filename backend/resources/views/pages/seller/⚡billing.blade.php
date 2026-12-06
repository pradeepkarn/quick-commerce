<?php

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Services\BillingService;
use App\Billing\Models\SubscriptionInvoice;
use App\Billing\Services\PlanLimits;
use App\Billing\Services\SubscriptionPaymentService;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The owner's plan, trial and usage; choosing a plan opens Razorpay Checkout for a UPI AutoPay or card mandate. */
new #[Layout('layouts.seller')] #[Title('Plan & Billing')] class extends Component {
    public function mount(): void
    {
        abort_unless($this->merchant() instanceof SellerProfile, 403);
    }

    private function merchant(): ?SellerProfile
    {
        return auth()->user()?->sellerProfile;
    }

    #[Computed]
    public function current(): ?MerchantSubscription
    {
        return app(BillingService::class)->current((int) $this->merchant()?->id);
    }

    /** @return list<array{limit: \App\Billing\Enums\PlanLimit, used: int, allowed: int|null}> */
    #[Computed]
    public function usage(): array
    {
        return app(PlanLimits::class)->summary((int) $this->merchant()?->id, $this->current);
    }

    public ?string $message = null;

    public ?string $error = null;

    #[Computed]
    public function canPayOnline(): bool
    {
        return app(SubscriptionPaymentService::class)->available();
    }

    /** @return Collection<int, SubscriptionInvoice> */
    #[Computed]
    public function invoices(): Collection
    {
        return SubscriptionInvoice::query()->where('merchant_id', (int) $this->merchant()?->id)->latest('issued_at')->limit(24)->get();
    }

    /** Makes the Razorpay subscription and asks the browser to open Checkout. */
    public function choose(int $planId): void
    {
        $this->resetMessages();
        $merchant = $this->ownerOrFail();
        $plan = Plan::query()->find($planId);
        if ($plan === null) {
            $this->error = 'Choose one of the plans below.';

            return;
        }

        try {
            $payments = app(SubscriptionPaymentService::class);
            $checkout = $payments->startCheckout($merchant, $plan);
            $this->dispatch('razorpay-subscribe', options: $payments->checkoutOptions($checkout, $merchant));
        } catch (DomainException $e) {
            $this->error = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $this->error = 'Could not start the payment. Please try again in a minute.';
        }
    }

    /** Razorpay Checkout's success callback. */
    public function confirm(string $paymentId, string $subscriptionId, string $signature): void
    {
        $this->resetMessages();
        try {
            $subscription = app(SubscriptionPaymentService::class)->confirm($this->ownerOrFail(), $paymentId, $subscriptionId, $signature);
            $this->message = $subscription->status === SubscriptionStatus::Trialing
                ? "Done. You're on {$subscription->planName()}; the first charge is on {$subscription->trial_ends_at?->timezone('Asia/Kolkata')->format('j M Y')}, when your trial ends."
                : "Done. You're on {$subscription->planName()}. Your invoice is below.";
        } catch (DomainException $e) {
            $this->error = $e->getMessage();
        }
        unset($this->current, $this->usage, $this->invoices);
    }

    public function cancelPlan(): void
    {
        $this->resetMessages();
        try {
            app(SubscriptionPaymentService::class)->cancel($this->ownerOrFail());
            $this->message = 'Your subscription stops at the end of the paid month. You can choose a plan again any time.';
        } catch (DomainException $e) {
            $this->error = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $this->error = 'Could not cancel right now. Please try again in a minute.';
        }
        unset($this->current);
    }

    private function ownerOrFail(): SellerProfile
    {
        $merchant = $this->merchant();
        abort_unless($merchant instanceof SellerProfile, 403);

        return $merchant;
    }

    private function resetMessages(): void
    {
        $this->message = null;
        $this->error = null;
    }

    /** @return Collection<int, Plan> */
    #[Computed]
    public function plans(): Collection
    {
        return Plan::query()->where('is_public', true)->where('is_active', true)->orderBy('sort_order')->get();
    }
}; ?>

<div class="max-w-4xl space-y-6">
    <div>
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Plan & Billing</h2>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">Your {{ brand_name() }} plan and what it includes. Prices are per month, plus 18% GST.</p>
    </div>

    @if (session('billing_notice'))
        <p role="alert" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">{{ session('billing_notice') }}</p>
    @endif
    @if ($sub = $this->current)
        @if (in_array($sub->status, [SubscriptionStatus::Lapsed, SubscriptionStatus::Cancelled], true))
            <p role="alert" class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200">
                Selling is paused: your stores are hidden from customers. Choose a plan below to switch selling back on at once. Orders already placed can still be packed and delivered, and your payouts continue.
            </p>
        @endif
    @endif
    @if ($message)
        <p role="status" class="rounded-lg bg-green-50 px-4 py-3 text-sm text-green-800 dark:bg-green-950/40 dark:text-green-200">{{ $message }}</p>
    @endif
    @if ($error)
        <p role="alert" class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800 dark:bg-red-950/40 dark:text-red-200">{{ $error }}</p>
    @endif

    <section class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
        @if ($sub = $this->current)
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-sm text-zinc-500">Your plan</p>
                    <p class="text-xl font-semibold text-zinc-900 dark:text-white">{{ $sub->planName() }}</p>
                </div>
                <span class="rounded-full px-3 py-1 text-sm {{ $sub->status->isServing() ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">{{ $sub->status->label() }}</span>
            </div>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">
                @if ($sub->status === SubscriptionStatus::Trialing && $sub->trial_ends_at)
                    Your free trial ends on {{ $sub->trial_ends_at->timezone('Asia/Kolkata')->format('j M Y') }} ({{ max(0, (int) ceil(now()->diffInDays($sub->trial_ends_at, false))) }} days left).
                @elseif ($sub->status === SubscriptionStatus::Complimentary)
                    Your plan is free of charge.
                @elseif ($sub->status === SubscriptionStatus::PastDue)
                    Your last payment didn't go through. Razorpay will try again; you can also choose your plan again below to pay now.
                    @if ($sub->grace_ends_at) Selling continues until {{ $sub->grace_ends_at->timezone('Asia/Kolkata')->format('j M Y') }}. @endif
                @elseif ($sub->current_period_end)
                    Paid until {{ $sub->current_period_end->timezone('Asia/Kolkata')->format('j M Y') }}.
                @endif
            </p>
            @if ($sub->billing === App\Billing\Enums\BillingMethod::Razorpay)
                <p class="mt-1 text-sm text-zinc-500">
                    Paid monthly by UPI AutoPay or card through Razorpay. Your bank tells you a day before each charge.
                    @if ($sub->cancel_at_period_end) <strong>Stops at the end of the paid month.</strong> @endif
                </p>
                @if (! $sub->cancel_at_period_end && $sub->status !== SubscriptionStatus::Cancelled)
                    <button type="button" wire:click="cancelPlan" wire:confirm="Stop your subscription at the end of the paid month?" class="mt-2 text-sm text-red-700 underline">Cancel subscription</button>
                @endif
            @endif
        @else
            <p class="font-medium text-zinc-900 dark:text-white">No plan yet</p>
            <p class="text-sm text-zinc-500">There are no limits on your account right now.</p>
        @endif

        <div class="mt-4 grid gap-3 sm:grid-cols-4">
            @foreach ($this->usage as $row)
                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/60">
                    <p class="text-xs text-zinc-500">{{ $row['limit']->label() }}</p>
                    <p class="text-lg font-semibold text-zinc-900 dark:text-white">{{ $row['used'] }} <span class="text-sm font-normal text-zinc-500">of {{ $row['allowed'] ?? 'unlimited' }}</span></p>
                </div>
            @endforeach
        </div>
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold text-zinc-900 dark:text-white">Plans</h3>
        <div class="grid gap-4 md:grid-cols-3">
            @foreach ($this->plans as $plan)
                @php($isCurrent = $this->current?->plan_id === $plan->id)
                <div class="flex flex-col gap-2 rounded-xl border p-5 {{ $isCurrent ? 'border-violet-500 ring-1 ring-violet-500' : 'border-zinc-200 dark:border-zinc-700' }} bg-white dark:bg-zinc-900">
                    <p class="font-semibold text-zinc-900 dark:text-white">{{ $plan->name }} @if ($isCurrent) <span class="ml-1 text-xs text-violet-700">Current</span> @endif</p>
                    <p class="text-2xl font-bold text-zinc-900 dark:text-white">₹{{ number_format($plan->monthly_price_paise / 100) }}<span class="text-sm font-normal text-zinc-500">/month + GST</span></p>
                    @if ($plan->description) <p class="text-sm text-zinc-500">{{ $plan->description }}</p> @endif
                    <ul class="mt-1 space-y-1 text-sm text-zinc-700 dark:text-zinc-300">
                        @foreach (App\Billing\Enums\PlanLimit::cases() as $limit)
                            <li>{{ $plan->limit($limit) === null ? 'Unlimited '.strtolower($limit->label()) : $limit->describe((int) $plan->limit($limit)) }}</li>
                        @endforeach
                    </ul>
                    @php($paidHere = $isCurrent && $this->current?->billing === App\Billing\Enums\BillingMethod::Razorpay && ! $this->current->cancel_at_period_end && in_array($this->current->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true))
                    @if ($this->canPayOnline && $plan->monthly_price_paise > 0 && ! $paidHere)
                        <button type="button" wire:click="choose({{ $plan->id }})" wire:loading.attr="disabled"
                                class="mt-auto rounded-lg bg-violet-600 px-4 py-2 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-60">
                            {{ $isCurrent ? 'Pay for this plan' : 'Choose '.$plan->name }}
                        </button>
                        <p class="text-xs text-zinc-500">₹{{ number_format($plan->grossMonthlyPaise() / 100, 2) }}/month with GST</p>
                    @endif
                </div>
            @endforeach
        </div>
        @if ($this->canPayOnline)
            <p class="text-sm text-zinc-500">You approve UPI AutoPay or a card once; Razorpay charges monthly. During a free trial the first charge is when the trial ends. Changing plan takes effect at once; the new price starts after the month you've paid for.</p>
        @else
            <p class="text-sm text-zinc-500">Online payment isn't switched on yet. To change your plan, <a href="{{ route('seller.support.create') }}" wire:navigate class="underline">contact support</a>.</p>
        @endif
    </section>

    <section class="space-y-2">
        <h3 class="text-lg font-semibold text-zinc-900 dark:text-white">Invoices</h3>
        <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-white text-sm dark:divide-zinc-700 dark:border-zinc-700 dark:bg-zinc-900">
            @forelse ($this->invoices as $invoice)
                <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <a href="{{ route('seller.billing.invoices.show', $invoice->id) }}" target="_blank" class="font-mono underline">{{ $invoice->number }}</a>
                    <span class="text-zinc-600 dark:text-zinc-300">{{ $invoice->plan_name }} · ₹{{ number_format($invoice->total_paise / 100, 2) }} · {{ $invoice->issued_at->timezone('Asia/Kolkata')->format('j M Y') }}</span>
                </li>
            @empty
                <li class="px-4 py-3 text-zinc-500">No invoices yet.</li>
            @endforelse
        </ul>
    </section>

    @script
    <script>
        // Opens Razorpay Checkout for the subscription the server just made; success goes back to confirm()
        $wire.on('razorpay-subscribe', ({ options }) => {
            const open = () => {
                const rzp = new window.Razorpay({
                    ...options,
                    handler: (r) => $wire.confirm(r.razorpay_payment_id, r.razorpay_subscription_id, r.razorpay_signature),
                    modal: { ondismiss: () => {} },
                });
                rzp.on('payment.failed', (r) => $wire.set('error', r?.error?.description || 'The payment did not go through. Please try again.'));
                rzp.open();
            };
            if (window.Razorpay) return open();
            const s = document.createElement('script');
            s.src = 'https://checkout.razorpay.com/v1/checkout.js';
            s.onload = open;
            s.onerror = () => $wire.set('error', 'Could not load the payment window. Check your internet and try again.');
            document.head.appendChild(s);
        });
    </script>
    @endscript
</div>

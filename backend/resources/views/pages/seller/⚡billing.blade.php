<?php

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Services\BillingService;
use App\Billing\Services\PlanLimits;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The owner's plan, trial and usage. Paying online arrives with billing Phase 2; until then plans change through support. */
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
        <p class="text-sm text-zinc-500 dark:text-zinc-400">Your Sprynt plan and what it includes. Prices are per month, plus 18% GST.</p>
    </div>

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
                @elseif ($sub->current_period_end)
                    Paid until {{ $sub->current_period_end->timezone('Asia/Kolkata')->format('j M Y') }}.
                @endif
            </p>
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
                </div>
            @endforeach
        </div>
        <p class="text-sm text-zinc-500">Online payment by UPI AutoPay or card is coming soon. To change your plan now, <a href="{{ route('seller.support.create') }}" wire:navigate class="underline">contact support</a>.</p>
    </section>
</div>

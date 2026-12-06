<?php

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Models\SubscriptionEvent;
use App\Billing\Models\SubscriptionInvoice;
use App\Billing\Services\SubscriptionPaymentService;
use App\Billing\Services\BillingService;
use App\Billing\Services\PlanLimits;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Merchant Plan')] class extends Component {
    #[Locked]
    public int $merchantId;

    public string $assignPlanId = '';

    public string $assignAs = 'complimentary';

    public string $assignMonths = '1';

    public string $assignNote = '';

    public string $assignReference = '';

    public string $extendDays = '7';

    public string $extendNote = '';

    public function mount(SellerProfile $sellerProfile): void
    {
        $this->merchantId = $sellerProfile->id;
    }

    #[Computed]
    public function merchant(): SellerProfile
    {
        return SellerProfile::query()->findOrFail($this->merchantId);
    }

    #[Computed]
    public function current(): ?MerchantSubscription
    {
        return app(BillingService::class)->current($this->merchantId);
    }

    /** @return list<array{limit: \App\Billing\Enums\PlanLimit, used: int, allowed: int|null}> */
    #[Computed]
    public function usage(): array
    {
        return app(PlanLimits::class)->summary($this->merchantId, $this->current);
    }

    /** @return Collection<int, Plan> */
    #[Computed]
    public function plans(): Collection
    {
        return Plan::query()->where('is_active', true)->orderBy('sort_order')->get();
    }

    /** @return Collection<int, SubscriptionEvent> */
    #[Computed]
    public function events(): Collection
    {
        return SubscriptionEvent::query()->where('merchant_id', $this->merchantId)->with('admin')->latest('id')->limit(50)->get();
    }

    public function assign(BillingService $billing): void
    {
        $admin = $this->admin();
        $this->validate([
            'assignPlanId' => ['required', Rule::exists('plans', 'id')->where('is_active', true)],
            'assignAs' => ['required', Rule::in(['complimentary', 'active', 'trialing'])],
            'assignMonths' => ['required_if:assignAs,active', 'integer', 'min:1', 'max:36'],
            'assignNote' => ['required', 'string', 'min:3', 'max:500'],
            'assignReference' => ['nullable', 'string', 'max:100'],
        ], ['assignNote.required' => 'Add a short reason (kept in the history).']);

        $plan = Plan::query()->findOrFail((int) $this->assignPlanId);
        $subscription = $billing->assign($this->merchant, $plan, SubscriptionStatus::from($this->assignAs), $admin, $this->assignNote, (int) $this->assignMonths, trim($this->assignReference) ?: null);
        AdminActivityLogger::log('billing.plan.assigned', $this->merchant, [
            'plan' => $plan->code, 'as' => $this->assignAs, 'months' => $this->assignAs === 'active' ? (int) $this->assignMonths : null, 'note' => $this->assignNote,
        ]);

        $this->reset(['assignPlanId', 'assignNote', 'assignReference']);
        $this->assignAs = 'complimentary';
        $this->assignMonths = '1';
        unset($this->current, $this->usage, $this->events);
        session()->flash('subscription_status', "{$this->merchant->store_name} is now on {$subscription->planName()} ({$subscription->status->label()}).");
    }

    public function extendTrial(BillingService $billing): void
    {
        $admin = $this->admin();
        $this->validate([
            'extendDays' => ['required', 'integer', 'min:1', 'max:180'],
            'extendNote' => ['required', 'string', 'min:3', 'max:500'],
        ], ['extendNote.required' => 'Add a short reason (kept in the history).']);

        $subscription = $this->current;
        if ($subscription === null || $subscription->status !== SubscriptionStatus::Trialing) {
            $this->addError('extendDays', 'Only a running trial can be extended.');

            return;
        }

        $billing->extendTrial($subscription, (int) $this->extendDays, $admin, $this->extendNote);
        AdminActivityLogger::log('billing.trial.extended', $this->merchant, ['days' => (int) $this->extendDays, 'note' => $this->extendNote]);
        $this->reset('extendNote');
        unset($this->current, $this->events);
        session()->flash('subscription_status', "Trial extended by {$this->extendDays} days.");
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, SubscriptionInvoice> */
    #[Computed]
    public function invoices(): \Illuminate\Database\Eloquent\Collection
    {
        return SubscriptionInvoice::query()->where('merchant_id', $this->merchantId)->latest('issued_at')->limit(24)->get();
    }

    public function cancelRazorpay(SubscriptionPaymentService $payments, bool $atPeriodEnd = true): void
    {
        $admin = $this->admin();
        try {
            $payments->cancel($this->merchant, $atPeriodEnd, $admin, $atPeriodEnd ? 'Cancelled by admin at period end' : 'Cancelled by admin now');
        } catch (\DomainException|\RuntimeException $e) {
            session()->flash('subscription_error', $e->getMessage());

            return;
        }
        AdminActivityLogger::log('billing.subscription.cancelled', $this->merchant, ['at_period_end' => $atPeriodEnd]);
        unset($this->current, $this->events);
        session()->flash('subscription_status', $atPeriodEnd ? 'The subscription stops at the end of the paid month.' : 'The subscription is cancelled.');
    }

    private function admin(): Admin
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof Admin && $admin->can(AdminPermissions::BILLING_SUBSCRIPTIONS_MANAGE), 403);

        return $admin;
    }
}; ?>

<div class="max-w-4xl space-y-6">
    @include('partials.admin-billing-nav')

    <div>
        <a href="{{ route('admin.billing.subscriptions') }}" wire:navigate class="text-sm text-zinc-500 hover:underline">← Merchant plans</a>
        <h1 class="text-2xl font-bold">{{ $this->merchant->store_name }}</h1>
        <a href="{{ route('admin.sellers.show', $this->merchant) }}" wire:navigate class="text-sm underline">Merchant profile and KYC</a>
    </div>

    @if (session('subscription_status'))
        <p role="status" class="rounded-lg bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950/40 dark:text-green-200">{{ session('subscription_status') }}</p>
    @endif

    @if (session('subscription_error'))
        <p role="alert" class="rounded-lg bg-red-50 px-4 py-2 text-sm text-red-800 dark:bg-red-950/40 dark:text-red-200">{{ session('subscription_error') }}</p>
    @endif

    <section class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
        @if ($sub = $this->current)
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-sm text-zinc-500">Current plan</p>
                    <p class="text-xl font-semibold">{{ $sub->planName() }}</p>
                    <p class="text-sm text-zinc-500">₹{{ number_format(($sub->plan_snapshot['monthly_price_paise'] ?? 0) / 100, 2) }}/month + GST · {{ $sub->billing->value === 'manual' ? 'set by admin' : 'Razorpay' }}</p>
                </div>
                <span class="rounded px-2 py-1 text-sm {{ $sub->status->isServing() ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">{{ $sub->status->label() }}</span>
            </div>
            @if ($sub->razorpay_subscription_id)
                <p class="mt-2 text-xs text-zinc-500">Razorpay {{ $sub->razorpay_mode }}: <span class="font-mono">{{ $sub->razorpay_subscription_id }}</span>{{ $sub->cancel_at_period_end ? ' · stops at the end of the paid month' : '' }}{{ $sub->grace_ends_at ? ' · grace until '.$sub->grace_ends_at->timezone('Asia/Kolkata')->format('j M Y') : '' }}</p>
                @can(App\Support\AdminPermissions::BILLING_SUBSCRIPTIONS_MANAGE)
                    @if ($sub->status !== App\Billing\Enums\SubscriptionStatus::Cancelled)
                        <div class="mt-2 flex flex-wrap gap-2">
                            @unless ($sub->cancel_at_period_end)
                                <flux:button size="sm" wire:click="cancelRazorpay(true)" wire:confirm="Stop charging at the end of the paid month?">Cancel at period end</flux:button>
                            @endunless
                            <flux:button size="sm" variant="danger" wire:click="cancelRazorpay(false)" wire:confirm="Cancel the Razorpay subscription now? Their stores are hidden from customers at once.">Cancel now</flux:button>
                        </div>
                    @endif
                @endcan
            @endif
            <p class="mt-3 text-sm">
                @if ($sub->trial_ends_at) Trial ends {{ $sub->trial_ends_at->timezone('Asia/Kolkata')->format('j M Y') }}.
                @elseif ($sub->current_period_end) Paid until {{ $sub->current_period_end->timezone('Asia/Kolkata')->format('j M Y') }}.
                @elseif ($sub->status === App\Billing\Enums\SubscriptionStatus::Complimentary) Free, no end date.
                @endif
            </p>
        @else
            <p class="font-medium">No plan</p>
            <p class="text-sm text-zinc-500">No limits apply until the merchant is on a plan.</p>
        @endif

        <div class="mt-4 grid gap-3 sm:grid-cols-4">
            @foreach ($this->usage as $row)
                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/60">
                    <p class="text-xs text-zinc-500">{{ $row['limit']->label() }}</p>
                    <p class="text-lg font-semibold {{ $row['allowed'] !== null && $row['used'] > $row['allowed'] ? 'text-red-600' : '' }}">{{ $row['used'] }} <span class="text-sm font-normal text-zinc-500">/ {{ $row['allowed'] ?? '∞' }}</span></p>
                </div>
            @endforeach
        </div>
    </section>

    @can(App\Support\AdminPermissions::BILLING_SUBSCRIPTIONS_MANAGE)
        <div class="grid gap-6 md:grid-cols-2">
            <form wire:submit="assign" class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <h2 class="font-semibold">Put on a plan</h2>
                <select wire:model="assignPlanId" class="h-10 w-full rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900" aria-label="Plan">
                    <option value="">Choose a plan</option>
                    @foreach ($this->plans as $plan)
                        <option value="{{ $plan->id }}">{{ $plan->name }} (₹{{ number_format($plan->monthly_price_paise / 100) }}/month)</option>
                    @endforeach
                </select>
                @error('assignPlanId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                <div class="space-y-1 text-sm">
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="assignAs" value="complimentary"> Complimentary (free, no end date)</label>
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="assignAs" value="active"> Paid outside Razorpay for</label>
                    @if ($assignAs === 'active')
                        <div class="ml-6 flex items-center gap-2">
                            <input type="number" min="1" max="36" wire:model="assignMonths" class="h-9 w-20 rounded-lg border border-zinc-300 px-2 dark:border-zinc-600 dark:bg-zinc-900" aria-label="Months"> months
                        </div>
                        @error('assignMonths') <p class="ml-6 text-xs text-red-600">{{ $message }}</p> @enderror
                        <input type="text" wire:model="assignReference" placeholder="Payment reference, e.g. UTR" class="ml-6 h-9 w-64 rounded-lg border border-zinc-300 px-2 dark:border-zinc-600 dark:bg-zinc-900" aria-label="Payment reference">
                        <p class="ml-6 text-xs text-zinc-500">A GST invoice is issued for the months paid.</p>
                    @endif
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="assignAs" value="trialing"> Free trial of this plan</label>
                </div>
                <input type="text" wire:model="assignNote" placeholder="Reason, e.g. pilot shop" class="h-10 w-full rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900" aria-label="Reason">
                @error('assignNote') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                <flux:button variant="primary" type="submit">Put on plan</flux:button>
                <p class="text-xs text-zinc-500">Takes effect now and ends the current plan. Limits never remove what the merchant already has.</p>
            </form>

            <form wire:submit="extendTrial" class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <h2 class="font-semibold">Extend the trial</h2>
                <div class="flex items-center gap-2 text-sm">
                    <input type="number" min="1" max="180" wire:model="extendDays" class="h-10 w-24 rounded-lg border border-zinc-300 px-3 dark:border-zinc-600 dark:bg-zinc-900" aria-label="Days"> more days
                </div>
                @error('extendDays') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                <input type="text" wire:model="extendNote" placeholder="Reason" class="h-10 w-full rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900" aria-label="Reason for extension">
                @error('extendNote') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                <flux:button type="submit" :disabled="$this->current?->status !== App\Billing\Enums\SubscriptionStatus::Trialing">Extend trial</flux:button>
            </form>
        </div>
    @endcan

    <section class="space-y-2">
        <h2 class="font-semibold">Invoices</h2>
        <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-700 dark:border-zinc-700">
            @forelse ($this->invoices as $invoice)
                <li class="flex flex-wrap justify-between gap-2 px-4 py-3">
                    <a href="{{ route('admin.billing.invoices.show', $invoice->id) }}" target="_blank" class="font-mono underline">{{ $invoice->number }}</a>
                    <span>₹{{ number_format($invoice->total_paise / 100, 2) }} · {{ $invoice->issued_at->timezone('Asia/Kolkata')->format('j M Y') }} · {{ $invoice->razorpay_payment_id ? 'Razorpay' : 'Manual' }}</span>
                </li>
            @empty
                <li class="px-4 py-3 text-zinc-500">No invoices yet.</li>
            @endforelse
        </ul>
    </section>

    <section class="space-y-2">
        <h2 class="font-semibold">History</h2>
        <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-700 dark:border-zinc-700">
            @forelse ($this->events as $event)
                <li class="flex flex-wrap justify-between gap-2 px-4 py-3">
                    <div>
                        <p class="font-medium">{{ str_replace(['.', '_'], ' ', ucfirst($event->type)) }}{{ $event->to_status ? ' → '.App\Billing\Enums\SubscriptionStatus::tryFrom($event->to_status)?->label() : '' }}</p>
                        @if ($event->note) <p class="text-zinc-500">{{ $event->note }}</p> @endif
                    </div>
                    <p class="text-zinc-500">{{ $event->created_at?->timezone('Asia/Kolkata')->format('j M Y, g:i a') }}{{ $event->admin ? ' · '.$event->admin->name : '' }}</p>
                </li>
            @empty
                <li class="px-4 py-3 text-zinc-500">Nothing yet.</li>
            @endforelse
        </ul>
    </section>
</div>

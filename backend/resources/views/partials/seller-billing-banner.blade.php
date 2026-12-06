{{-- Plan status across the owner's panel: trial ending, payment due, selling paused (docs/prompts/saas-billing.md) --}}
@php
    $billingSub = isset($sellerProfile) && $sellerProfile ? app(App\Billing\Services\BillingService::class)->current($sellerProfile->id) : null;
    $billingDay = fn ($d) => $d?->timezone('Asia/Kolkata')->format('j M');
    $billingBanner = match (true) {
        $billingSub === null => null,
        in_array($billingSub->status, [App\Billing\Enums\SubscriptionStatus::Lapsed, App\Billing\Enums\SubscriptionStatus::Cancelled], true)
            => ['red', 'Selling is paused: your stores are hidden from customers because your plan is unpaid. Orders already placed can still be packed.', 'Pay now'],
        $billingSub->status === App\Billing\Enums\SubscriptionStatus::PastDue
            => ['amber', 'Your plan payment is due. Your stores keep selling until '.$billingDay($billingSub->grace_ends_at).'.', 'Pay now'],
        $billingSub->status === App\Billing\Enums\SubscriptionStatus::Trialing && $billingSub->billing === App\Billing\Enums\BillingMethod::Manual
            && $billingSub->trial_ends_at !== null && $billingSub->trial_ends_at->lte(now()->addDays(3))
            => ['amber', 'Your free trial ends on '.$billingDay($billingSub->trial_ends_at).'. Choose a plan to keep selling.', 'Choose a plan'],
        default => null,
    };
@endphp
@if ($billingBanner && ! request()->routeIs('seller.billing'))
    <div role="alert" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3 text-sm {{ $billingBanner[0] === 'red' ? 'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200' : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200' }}">
        <span>{{ $billingBanner[1] }}</span>
        <a href="{{ route('seller.billing') }}" wire:navigate class="font-semibold underline">{{ $billingBanner[2] }}</a>
    </div>
@endif

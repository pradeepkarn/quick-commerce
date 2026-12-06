{{-- Tabs shared by the Plans & Billing pages --}}
@php($tabs = array_filter([
    ['route' => 'admin.billing.subscriptions', 'label' => 'Merchants', 'can' => App\Support\AdminPermissions::BILLING_SUBSCRIPTIONS_VIEW],
    ['route' => 'admin.billing.invoices', 'label' => 'Invoices', 'can' => App\Support\AdminPermissions::BILLING_SUBSCRIPTIONS_VIEW],
    ['route' => 'admin.billing.plans', 'label' => 'Plans', 'can' => App\Support\AdminPermissions::BILLING_PLANS_MANAGE],
    ['route' => 'admin.billing.settings', 'label' => 'Settings', 'can' => App\Support\AdminPermissions::BILLING_PLANS_MANAGE],
], fn ($t) => auth('admin')->user()?->can($t['can'])))
<nav class="flex gap-1 border-b border-zinc-200 text-sm dark:border-zinc-700" aria-label="Plans and billing">
    @foreach ($tabs as $tab)
        <a href="{{ route($tab['route']) }}" wire:navigate
           class="-mb-px border-b-2 px-3 py-2 font-medium {{ request()->routeIs($tab['route'].'*') ? 'border-violet-600 text-violet-700 dark:text-violet-300' : 'border-transparent text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200' }}">{{ $tab['label'] }}</a>
    @endforeach
</nav>

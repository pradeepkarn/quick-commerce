{{-- The seller app's menu on phones: Home, Orders, Products, Add, More. More opens the full menu (payments,
     reports, help, profile, settings). Hidden from md up, where the sidebar has everything. --}}
@props(['locked' => false])
@php
    $tab = fn (bool $active) => 'flex flex-col items-center gap-0.5 px-1 pb-1.5 pt-2 text-[11px] font-semibold '.($active ? 'text-zinc-900 dark:text-white' : 'text-zinc-500 dark:text-zinc-400');
    $pill = fn (bool $active) => 'relative flex h-7 w-12 items-center justify-center rounded-full '.($active ? 'bg-amber-100 dark:bg-amber-900/40' : '');
    $home = request()->routeIs('seller.dashboard');
    $orders = request()->routeIs('seller.orders.*');
    $products = request()->routeIs('seller.products.index', 'seller.products.edit');
    $adding = request()->routeIs('seller.products.create');
@endphp
<nav class="fixed inset-x-0 bottom-0 z-40 border-t border-zinc-200 bg-white/95 backdrop-blur-md md:hidden dark:border-zinc-800 dark:bg-zinc-900/95"
     style="padding-bottom: env(safe-area-inset-bottom)" aria-label="Seller menu" data-test="seller-tabs">
    <div class="mx-auto grid max-w-lg grid-cols-5 items-end">
        @unless ($locked)
            <a href="{{ route('seller.dashboard') }}" wire:navigate @if ($home) aria-current="page" @endif class="{{ $tab($home) }}" data-test="seller-tab-home">
                <span class="{{ $pill($home) }}"><flux:icon name="home" :variant="$home ? 'solid' : 'outline'" class="size-6" /></span>
                Home
            </a>
        @else
            <span></span>
        @endunless
        <a href="{{ route('seller.orders.index') }}" wire:navigate @if ($orders) aria-current="page" @endif class="{{ $tab($orders) }}" data-test="seller-tab-orders">
            <span class="{{ $pill($orders) }}">
                <flux:icon name="shopping-bag" :variant="$orders ? 'solid' : 'outline'" class="size-6" />
                <span class="absolute -right-2 -top-1.5"><x-seller-placed-orders-badge /></span>
            </span>
            Orders
        </a>
        @unless ($locked)
            <a href="{{ route('seller.products.index') }}" wire:navigate @if ($products) aria-current="page" @endif class="{{ $tab($products) }}" data-test="seller-tab-products">
                <span class="{{ $pill($products) }}"><flux:icon name="cube" :variant="$products ? 'solid' : 'outline'" class="size-6" /></span>
                Products
            </a>
            <a href="{{ route('seller.products.create') }}" wire:navigate @if ($adding) aria-current="page" @endif class="{{ $tab($adding) }}" data-test="seller-tab-add">
                <span class="-mt-4 flex size-12 items-center justify-center rounded-full bg-amber-500 text-zinc-900 shadow-lg ring-4 ring-white dark:ring-zinc-900"><flux:icon.plus class="size-7" /></span>
                Add
            </a>
        @else
            <span></span><span></span>
        @endunless
        <button type="button" x-on:click="mobileMenuOpen = true" class="{{ $tab(false) }}" data-test="seller-tab-more">
            <span class="{{ $pill(false) }}"><flux:icon.bars-3 class="size-6" /></span>
            More
        </button>
    </div>
</nav>

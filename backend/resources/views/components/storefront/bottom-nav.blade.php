{{-- The shop's menu on phones, like an app: Home, Categories, Search, Cart, Account. Hidden from md up, where the
     header has everything. Search opens the search overlay when the page has the search box. --}}
@props(['search' => true])
@php
    $tab = fn (bool $active) => 'flex flex-col items-center gap-0.5 px-1 pb-1.5 pt-2 text-[11px] font-semibold '.($active ? 'text-zinc-900 dark:text-white' : 'text-zinc-500 dark:text-zinc-400');
    $pill = fn (bool $active) => 'flex h-7 w-12 items-center justify-center rounded-full '.($active ? 'bg-amber-100 dark:bg-amber-900/40' : '');
    $home = request()->routeIs('home');
    $browse = request()->routeIs('products.index', 'product.show');
    $account = request()->routeIs('dashboard', 'orders.*', 'addresses.*', 'profile.*', 'security.*', 'appearance.*', 'support.*', 'wishlist', 'login', 'register');
@endphp
<nav class="fixed inset-x-0 bottom-0 z-40 border-t border-zinc-200 bg-white/95 backdrop-blur-md md:hidden dark:border-zinc-800 dark:bg-zinc-900/95"
     style="padding-bottom: env(safe-area-inset-bottom)" aria-label="Shop menu" data-test="shop-tabs">
    <div class="mx-auto grid max-w-lg grid-cols-5">
        <a href="{{ route('home') }}" wire:navigate @if ($home) aria-current="page" @endif class="{{ $tab($home) }}" data-test="shop-tab-home">
            <span class="{{ $pill($home) }}"><flux:icon name="home" :variant="$home ? 'solid' : 'outline'" class="size-6" /></span>
            Home
        </a>
        <a href="{{ route('products.index') }}" wire:navigate @if ($browse) aria-current="page" @endif class="{{ $tab($browse) }}" data-test="shop-tab-browse">
            <span class="{{ $pill($browse) }}"><flux:icon name="squares-2x2" :variant="$browse ? 'solid' : 'outline'" class="size-6" /></span>
            Categories
        </a>
        @if ($search)
            <button type="button" x-data x-on:click="window.dispatchEvent(new Event('open-search'))" class="{{ $tab(false) }}" data-test="shop-tab-search">
                <span class="{{ $pill(false) }}"><flux:icon.magnifying-glass class="size-6" /></span>
                Search
            </button>
        @else
            <a href="{{ route('products.index') }}" wire:navigate class="{{ $tab(false) }}" data-test="shop-tab-search">
                <span class="{{ $pill(false) }}"><flux:icon.magnifying-glass class="size-6" /></span>
                Search
            </a>
        @endif
        <livewire:bottom-nav-cart :active="request()->routeIs('cart', 'checkout*')" />
        <a href="{{ auth()->check() ? route('dashboard') : route('login') }}" wire:navigate @if ($account) aria-current="page" @endif class="{{ $tab($account) }}" data-test="shop-tab-account">
            <span class="{{ $pill($account) }}"><flux:icon name="user-circle" :variant="$account ? 'solid' : 'outline'" class="size-6" /></span>
            Account
        </a>
    </div>
</nav>

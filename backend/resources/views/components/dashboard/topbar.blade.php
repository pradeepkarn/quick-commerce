@props([
    'title' => null,
    'role' => 'user',
    'guard' => 'web',
    // Phones: where the back arrow goes on an inner page (the seller app); none shows the menu button as before
    'back' => null,
])

<header class="sticky top-0 z-20 flex h-16 shrink-0 items-center justify-between gap-2 border-b border-zinc-200 bg-white/80 px-3 sm:px-4 md:px-8 backdrop-blur-md dark:border-zinc-800 dark:bg-zinc-900/80">
    <div class="flex min-w-0 flex-1 items-center gap-1.5 sm:gap-3">
        @if ($back)
            <a href="{{ $back }}" wire:navigate class="shrink-0 p-2 rounded-lg text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 md:hidden dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-white" aria-label="Back" data-test="topbar-back">
                <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18"/></svg>
            </a>
        @endif
        <button type="button"
                @click="mobileMenuOpen = true"
                class="shrink-0 p-2 rounded-lg text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 md:hidden dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-white transition cursor-pointer {{ $back ? 'hidden' : '' }}"
                aria-label="Open sidebar">
            <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
            </svg>
        </button>
        <h1 class="line-clamp-2 text-[15px] leading-tight font-semibold text-zinc-900 sm:line-clamp-1 sm:text-base md:text-lg dark:text-white">
            {{ $title ?? ($role === 'admin' ? brand_name('admin') : ($role === 'seller' ? brand_name('seller') : 'Dashboard')) }}
        </h1>
    </div>

    <div class="flex shrink-0 items-center gap-2 sm:gap-3">
        {{-- Slot 1: Role switch (Customer <-> Seller / Storefront) --}}
        <x-dashboard.role-switch :role="$role" />

        {{-- Slot 2: Appearance switcher (Light / Dark / System); on phones it sits in the account menu --}}
        <div class="hidden sm:block">
            <x-theme-switcher />
        </div>

        {{-- Slot 3: Account menu / Logout (Far right) --}}
        <x-dashboard.account-menu :guard="$guard" :role="$role" />
    </div>
</header>


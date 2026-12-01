<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <x-seo-head :seo="$seo ?? null" />

    <x-brand.favicon />

    @include('partials.brand-fonts-preload')
    @stack('preload')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.theme-script')
</head>
{{-- The public pages: the landing page and the legal pages. Customers shop in the app (Decision D2). --}}
<body class="brand min-h-screen bg-zinc-50 font-sans text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    <x-support-session-bar />
    <header class="sticky top-0 z-40 border-b border-zinc-200 bg-white/90 backdrop-blur-md dark:border-zinc-800 dark:bg-zinc-900/90">
        <div class="mx-auto flex h-16 max-w-7xl items-center justify-between gap-4 px-4 sm:px-6 md:h-20 lg:px-8">
            <a href="{{ route('home') }}" aria-label="{{ brand_name() }} home" class="flex items-center font-bold tracking-tight text-zinc-900 dark:text-white" wire:navigate>
                <x-brand.logo area="storefront" size="xl" class="max-[359px]:h-10" />
            </a>

            <div class="flex items-center gap-2 sm:gap-3">
                <div class="hidden sm:block">
                    <x-theme-switcher />
                </div>
                @auth
                    <a href="{{ route('dashboard') }}" class="inline-flex items-center rounded-lg border border-zinc-200 bg-white px-3.5 py-1.5 text-sm font-medium text-zinc-800 shadow-xs hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700 transition" wire:navigate>
                        Seller dashboard
                    </a>
                @else
                    <a href="{{ route('login') }}" class="text-sm font-medium text-zinc-700 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white transition" wire:navigate>
                        Seller log in
                    </a>
                    <a href="{{ route('seller.apply') }}" class="inline-flex items-center rounded-lg bg-zinc-900 px-3.5 py-1.5 text-sm font-medium text-white shadow-xs hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition">
                        List your shop
                    </a>
                @endauth
            </div>
        </div>
    </header>

    <main class="min-h-[calc(100vh-16rem)]">
        {{ $slot }}
    </main>

    <footer class="border-t border-zinc-200 bg-white py-12 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col items-center justify-between gap-6 sm:flex-row">
                <x-brand.logo area="storefront" size="footer" />
                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                    &copy; {{ date('Y') }} {{ brand_name() }}. All rights reserved.
                </p>
                <div class="flex flex-wrap items-center justify-center gap-x-4 gap-y-2 text-xs text-zinc-500 dark:text-zinc-400">
                    <a href="{{ route('seller.apply') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition">Sell on {{ brand_name() }}</a>
                    <span>&middot;</span>
                    <a href="{{ route('grievance-officer') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>Grievance Officer</a>
                </div>
            </div>
            <div class="mt-8 flex flex-col items-center gap-3">
                <x-storefront.install-app class="w-full max-w-sm" />
            </div>
            <nav aria-label="Policies" class="mt-6 flex flex-wrap items-center justify-center gap-x-4 gap-y-2 border-t border-zinc-100 pt-6 text-xs text-zinc-500 dark:border-zinc-800 dark:text-zinc-400" data-test="footer-policies">
                @foreach (['about-us' => 'About Us', 'contact-us' => 'Contact Us', 'shipping-policy' => 'Delivery', 'return-policy' => 'Returns & Refunds', 'terms-and-conditions' => 'Terms & Conditions', 'privacy-policy' => 'Privacy Policy'] as $policySlug => $policyLabel)
                    <a href="{{ route('content.page', $policySlug) }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>{{ $policyLabel }}</a>
                @endforeach
            </nav>
        </div>
    </footer>

    @include('partials.shop-app')
</body>
</html>

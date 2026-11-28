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
    @stack('schema')
</head>
<body class="brand min-h-screen bg-zinc-50 font-sans text-zinc-900 antialiased selection:bg-amber-500 selection:text-zinc-900 max-md:pb-[calc(4rem+env(safe-area-inset-bottom))] dark:bg-zinc-950 dark:text-zinc-100">
    <x-support-session-bar />
    <x-coupon-promo-bar />
    <!-- Storefront Header Navigation -->
    <header class="sticky top-0 z-40 border-b border-zinc-200 bg-white/90 backdrop-blur-md dark:border-zinc-800 dark:bg-zinc-900/90">
        <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3 sm:px-6 md:h-20 md:flex-nowrap md:py-0 lg:px-8">
            <!-- Brand Logo -->
            <div class="flex items-center gap-6">
                <a href="{{ route('home') }}" aria-label="{{ brand_name() }} home" class="flex items-center gap-2.5 font-bold tracking-tight text-zinc-900 dark:text-white" wire:navigate>
                    {{-- Slightly smaller on the narrowest phones so the header row still fits --}}
                    <x-brand.logo area="storefront" size="xl" class="max-[359px]:h-10" />
                </a>

                <nav class="hidden xl:flex items-center gap-1">
                    <a href="{{ route('products.index') }}" class="whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800 transition" wire:navigate>
                        All Products
                    </a>
                    {{-- Category links wait for the mega menu (Category::navCategories() has the list) --}}
                </nav>
            </div>

            <!-- Search (inline from md; own row + full-screen overlay on mobile) -->
            <div class="order-last flex w-full md:order-none md:w-auto md:flex-1 md:justify-center">
                <livewire:search-box />
            </div>

            <!-- Theme, Cart & Customer Account / Auth Links -->
            <div class="flex items-center gap-2 sm:gap-3">
                {{-- Hidden on phones so the logo and account links fit one row --}}
                <div class="hidden sm:block">
                    <x-theme-switcher />
                </div>

                {{-- Wishlist: the count follows every heart on the page --}}
                <a href="{{ route('wishlist') }}" wire:navigate x-data aria-label="Wishlist" data-test="header-wishlist"
                   class="relative inline-flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-sm font-medium text-zinc-800 shadow-xs transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700">
                    <svg class="h-5 w-5 text-zinc-700 dark:text-zinc-300" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                    </svg>
                    <span class="hidden 2xl:inline">Wishlist</span>
                    <span x-cloak x-show="$store.wishlist && $store.wishlist.ids.length > 0"
                          x-text="$store.wishlist ? ($store.wishlist.ids.length > 99 ? '99+' : $store.wishlist.ids.length) : ''"
                          class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-rose-500 px-1.5 text-xs font-bold text-white"></span>
                </a>

                <livewire:header-cart-badge />

                @auth
                    <a href="{{ route('dashboard') }}" class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3.5 py-1.5 text-sm font-medium text-zinc-800 shadow-xs hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700 transition" wire:navigate>
                        <svg class="h-4 w-4 text-zinc-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z" />
                        </svg>
                        <span>Dashboard</span>
                    </a>
                @else
                    <a href="{{ route('login') }}" class="text-sm font-medium text-zinc-700 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white transition" wire:navigate>
                        Log in
                    </a>
                    <a href="{{ route('register') }}" class="inline-flex items-center rounded-lg bg-zinc-900 px-3.5 py-1.5 text-sm font-medium text-white shadow-xs hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition" wire:navigate>
                        Register
                    </a>
                @endauth
            </div>
        </div>
    </header>

    <!-- Main Content Container -->
    <main class="min-h-[calc(100vh-16rem)]">
        {{ $slot }}
    </main>

    <!-- Storefront Footer -->
    <footer class="border-t border-zinc-200 bg-white py-12 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col items-center justify-between gap-6 sm:flex-row">
                <div class="flex items-center gap-2">
                    <x-brand.logo area="storefront" size="footer" />
                </div>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                    &copy; {{ date('Y') }} {{ brand_name() }}. All rights reserved. Premium multi-seller marketplace.
                </p>
                <div class="flex flex-wrap items-center justify-center gap-x-4 gap-y-2 text-xs text-zinc-500 dark:text-zinc-400">
                    <a href="{{ config('catalog.sell_page_public') ? route('sell') : route('seller.apply') }}" @if (config('catalog.sell_page_public')) wire:navigate @endif class="hover:text-zinc-800 dark:hover:text-zinc-200 transition">Sell on {{ brand_name() }}</a>
                    <span>&middot;</span>
                    <a href="{{ route('products.index') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>All Categories</a>
                    <span>&middot;</span>
                    <a href="{{ route('blog.index') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>Blog</a>
                    <span>&middot;</span>
                    <a href="{{ route('bulk-orders') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>Bulk &amp; corporate orders</a>
                    <span>&middot;</span>
                    <a href="{{ route('support.index') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>Help &amp; Support</a>
                    <span>&middot;</span>
                    <a href="{{ route('grievance-officer') }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>Grievance Officer</a>
                </div>
            </div>
            <div class="mt-8 flex flex-col items-center gap-3">
                <x-storefront.install-app class="w-full max-w-sm" />
                @if (Route::has('maker.login'))
                    <a href="{{ route('maker.login') }}" class="text-xs font-semibold text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white" data-test="footer-maker-sign-in">Handmade makers: sign in to your maker page →</a>
                @endif
            </div>
            {{-- Offers by email: double opt-in, the visitor confirms from their inbox (docs/prompts/brevo.md) --}}
            <div id="newsletter" class="mt-8 flex flex-col items-center gap-3 text-center" data-test="footer-newsletter">
                <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Get offers and new arrivals by email</p>
                @if (session('newsletter_status'))
                    <p class="rounded-lg bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300" data-test="newsletter-status">{{ session('newsletter_status') }}</p>
                @else
                    <form method="POST" action="{{ route('newsletter.subscribe') }}#newsletter" class="flex w-full max-w-sm gap-2">
                        @csrf
                        <label for="newsletter-email" class="sr-only">Email address</label>
                        <input id="newsletter-email" name="email" type="email" required maxlength="190" autocomplete="email" placeholder="you@example.com" value="{{ old('email') }}"
                               class="min-w-0 flex-1 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        <input type="text" name="website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true" />
                        <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">Sign up</button>
                    </form>
                    @if ($errors->newsletter->has('email'))
                        <p class="text-xs text-red-600">{{ $errors->newsletter->first('email') }}</p>
                    @endif
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400">We'll send a confirmation link first. Unsubscribe anytime. Order emails aren't affected.</p>
                @endif
            </div>

            {{-- Policy pages: customers and Google Merchant Center both look for them on every page --}}
            <nav aria-label="Policies" class="mt-6 flex flex-wrap items-center justify-center gap-x-4 gap-y-2 border-t border-zinc-100 pt-6 text-xs text-zinc-500 dark:border-zinc-800 dark:text-zinc-400" data-test="footer-policies">
                @foreach (['about-us' => 'About Us', 'contact-us' => 'Contact Us', 'shipping-policy' => 'Shipping & Delivery', 'return-policy' => 'Returns & Refunds', 'terms-and-conditions' => 'Terms & Conditions', 'privacy-policy' => 'Privacy Policy'] as $policySlug => $policyLabel)
                    <a href="{{ route('content.page', $policySlug) }}" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" wire:navigate>{{ $policyLabel }}</a>
                @endforeach
                @if (app(\App\Insights\VisitorTracker::class)->settings()->tracking_enabled)
                    <button type="button" x-data x-on:click="$dispatch('open-cookie-choices')" class="hover:text-zinc-800 dark:hover:text-zinc-200 transition" data-test="footer-cookie-choices">Cookie choices</button>
                @endif
            </nav>
        </div>
    </footer>

    <x-storefront.bottom-nav />
    @include('partials.shop-app')

    <x-insights.consent-banner />
    <x-insights.meta-pixel />
    <x-auth.google-one-tap />

    {{-- The shopper's saved products, for the hearts and the header count (resources/js/app.js) --}}
    <script type="application/json" id="kh-wishlist">@json(app(\App\Wishlist\WishlistService::class)->ids())</script>
</body>
</html>


<?php

namespace App\Livewire\Storefront;

use App\Support\SeoData;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The public landing page. Customers shop in the app (docs/prompts/cleanup-and-saas.md, Decision D2); this page
 * says what the service is, points to the app, and invites local shops to sell.
 */
new #[Layout('layouts.storefront')] class extends Component {
    public function seo(): SeoData
    {
        return SeoData::make(
            title: brand_name().': groceries and essentials in minutes',
            description: 'Order from local shops near you and get it delivered in minutes. Shopkeepers can list their shop and reach customers nearby.',
            canonical: route('home'),
        );
    }
}; ?>

<div class="mx-auto max-w-5xl px-4 py-12 sm:py-20" data-test="landing">
    <section class="text-center">
        <h1 class="text-3xl font-extrabold tracking-tight text-zinc-900 sm:text-5xl dark:text-white">
            {{ brand_name() }}: at your door in minutes
        </h1>
        <p class="mx-auto mt-4 max-w-2xl text-base text-zinc-600 sm:text-lg dark:text-zinc-300">
            Groceries and daily essentials from shops near you, delivered fast. Get the app to start shopping.
        </p>
        <div class="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
            <x-storefront.install-app class="w-full max-w-xs" />
        </div>
    </section>

    <section class="mt-16 grid gap-4 sm:grid-cols-3">
        @foreach ([
            ['Order in the app', 'Pick what you need from shops that deliver to your address.'],
            ['Delivered in minutes', 'A rider brings it from the nearest shop, and you track it live.'],
            ['Pay your way', 'UPI, card or cash on delivery.'],
        ] as [$heading, $text])
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <h2 class="text-base font-bold text-zinc-900 dark:text-white">{{ $heading }}</h2>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ $text }}</p>
            </div>
        @endforeach
    </section>

    <section class="mt-16 rounded-2xl bg-zinc-900 p-8 text-center text-white dark:bg-zinc-800" data-test="landing-sell">
        <h2 class="text-2xl font-bold">Own a shop? Sell on {{ brand_name() }}</h2>
        <p class="mx-auto mt-2 max-w-xl text-sm text-zinc-300">List your products, get orders from customers nearby, and we handle delivery.</p>
        <a href="{{ route('seller.apply') }}" class="mt-6 inline-flex rounded-lg bg-white px-5 py-2.5 text-sm font-bold text-zinc-900 hover:bg-zinc-100">List your shop</a>
    </section>
</div>

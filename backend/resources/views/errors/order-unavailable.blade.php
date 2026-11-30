{{-- An order that was removed, or that this visitor can no longer see (docs/prompts/order-admin-actions.md) --}}
@component('layouts.storefront', ['seo' => \App\Support\SeoData::make(title: 'Order not available', robots: 'noindex, nofollow')])
    <div class="mx-auto max-w-xl px-4 py-20 text-center" data-test="order-unavailable">
        <h1 class="text-2xl font-black tracking-tight text-zinc-900 dark:text-white">Order not available</h1>
        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">This order is no longer available. If you think this is a mistake, please contact our support team.</p>
        <div class="mt-6 flex flex-wrap justify-center gap-3">
            <a href="{{ url('/') }}" class="rounded-xl bg-amber-500 px-5 py-2.5 text-sm font-bold text-zinc-950 hover:bg-amber-400">Go to the shop</a>
            <a href="{{ route('support.index') }}" class="rounded-xl border border-zinc-300 px-5 py-2.5 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Help &amp; support</a>
        </div>
    </div>
@endcomponent

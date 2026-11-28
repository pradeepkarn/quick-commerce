{{-- The footer sign-up's confirm link (docs/prompts/brevo.md) --}}
@component('layouts.storefront', ['seo' => \App\SEO\SeoData::make(title: $confirmed ? 'You are subscribed' : 'Link expired', robots: 'noindex, nofollow')])
    <div class="mx-auto max-w-xl px-4 py-20 text-center" data-test="newsletter-confirmed">
        @if ($confirmed)
            <h1 class="text-2xl font-black tracking-tight text-zinc-900 dark:text-white">You're subscribed</h1>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">Thanks for confirming. We'll email you offers and new arrivals now and then. You can unsubscribe at any time from the link in every email.</p>
        @else
            <h1 class="text-2xl font-black tracking-tight text-zinc-900 dark:text-white">This link has expired</h1>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">The confirmation link is no longer valid or was already used. You can sign up again from the bottom of any page.</p>
        @endif
        <div class="mt-6">
            <a href="{{ url('/') }}" class="rounded-xl bg-amber-500 px-5 py-2.5 text-sm font-bold text-zinc-950 hover:bg-amber-400">Go to the shop</a>
        </div>
    </div>
@endcomponent

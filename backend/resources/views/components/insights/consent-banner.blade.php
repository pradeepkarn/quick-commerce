{{-- Cookie banner for visitor insights (docs/prompts/visitor-insights.md). Shown only while tracking is on. --}}
@php
    $insightsTracker = app(\App\Insights\VisitorTracker::class);
    $insightsSettings = $insightsTracker->settings();
    $insightsChoice = $insightsTracker->consentChoice();
@endphp
@if ($insightsSettings->tracking_enabled)
    <div x-data="{ open: @js($insightsTracker->shouldAsk()) }"
         x-on:open-cookie-choices.window="open = true"
         x-show="open" x-cloak @unless ($insightsTracker->shouldAsk()) style="display: none" @endunless
         class="fixed inset-x-0 bottom-0 max-md:bottom-[calc(4rem+env(safe-area-inset-bottom))] z-50 p-3 sm:p-4"
         role="dialog" aria-labelledby="cookie-banner-title" data-test="cookie-banner">
        <div class="mx-auto max-w-3xl rounded-2xl border border-zinc-200 bg-white p-4 shadow-xl sm:p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 id="cookie-banner-title" class="text-sm font-semibold text-zinc-900 dark:text-white">Cookie choices</h2>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ $insightsSettings->bannerText() }}</p>
            @if ($insightsChoice)
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400" data-test="cookie-current-choice">
                    Your choice now: {{ $insightsChoice === 'all' ? 'personalisation allowed' : 'essential cookies only' }}.
                </p>
            @endif
            <form method="POST" action="{{ route('insights.consent') }}" class="mt-3 flex flex-wrap items-center gap-2">
                @csrf
                {{-- The outside site the visitor first came from (kept across wire:navigate) --}}
                <input type="hidden" name="referrer" x-init="$el.value = document.referrer" />
                <button type="submit" name="choice" value="all" data-test="cookie-allow"
                        class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">
                    Allow personalisation
                </button>
                <button type="submit" name="choice" value="essential" data-test="cookie-essential"
                        class="rounded-lg border border-zinc-300 px-4 py-2 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-200 dark:hover:bg-zinc-800">
                    Essential only
                </button>
                <a href="{{ route('content.page', 'privacy-policy') }}" class="text-xs text-zinc-500 underline hover:text-zinc-800 dark:text-zinc-400">Privacy Policy</a>
                @if ($insightsChoice)
                    <button type="button" x-on:click="open = false" class="ml-auto text-xs text-zinc-500 hover:text-zinc-800 dark:text-zinc-400">Close</button>
                @endif
            </form>
        </div>
    </div>
@endif

@props([
    'title',
    'description' => null,
    'url',
    'hidden' => false,
])

{{-- How a page looks in a Google result; used by the SEO editors --}}
<div>
    <p class="text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Search result preview</p>
    <div class="mt-2 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-950" data-test="seo-preview">
        @if ($hidden)
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Hidden: this page will not appear in search results.</p>
        @else
            <p class="truncate text-xs text-zinc-600 dark:text-zinc-400">{{ $url }}</p>
            <p class="mt-0.5 text-lg leading-snug text-blue-800 dark:text-blue-400">{{ $title }}</p>
            @if (filled($description))
                <p class="mt-0.5 text-sm text-zinc-600 dark:text-zinc-400">{{ $description }}</p>
            @else
                <p class="mt-0.5 text-sm italic text-zinc-400">No description: Google picks text from the page.</p>
            @endif
        @endif
    </div>
</div>

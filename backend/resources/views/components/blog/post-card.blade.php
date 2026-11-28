@props(['post'])

{{-- A post on the blog list, tag pages and "More from the blog" --}}
<article class="group flex flex-col overflow-hidden rounded-2xl border border-zinc-200 bg-white transition hover:shadow-md dark:border-zinc-800 dark:bg-zinc-900" data-test="blog-card">
    @if ($post->cover)
        <a href="{{ $post->url() }}" wire:navigate class="block aspect-[1200/630] overflow-hidden bg-zinc-100 dark:bg-zinc-800" tabindex="-1" aria-hidden="true">
            <img src="{{ $post->cover->url() }}" alt="" loading="lazy" class="size-full object-cover transition duration-300 group-hover:scale-[1.02]" />
        </a>
    @endif
    <div class="flex flex-1 flex-col gap-2 p-4">
        @if ($post->tags->isNotEmpty())
            <div class="flex flex-wrap gap-1.5">
                @foreach ($post->tags->take(3) as $tag)
                    <a href="{{ $tag->url() }}" wire:navigate class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800 hover:bg-amber-100 dark:bg-amber-950/50 dark:text-amber-300">{{ $tag->name }}</a>
                @endforeach
            </div>
        @endif
        <h2 class="text-base font-bold leading-snug text-zinc-900 dark:text-white">
            <a href="{{ $post->url() }}" wire:navigate class="hover:underline">{{ $post->title }}</a>
        </h2>
        <p class="line-clamp-3 text-sm text-zinc-600 dark:text-zinc-400">{{ $post->summary(180) }}</p>
        <p class="mt-auto pt-2 text-xs text-zinc-500 dark:text-zinc-400">
            <time datetime="{{ $post->published_at?->toDateString() }}">{{ $post->published_at?->timezone(config('app.timezone'))->format('j M Y') }}</time>
            &middot; {{ $post->readingMinutes() }} min read
        </p>
    </div>
</article>

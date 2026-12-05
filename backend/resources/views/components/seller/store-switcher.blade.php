@props(['stores', 'current' => null])

{{-- The store being worked in. Switching starts the store's pages fresh. --}}
<div class="mb-4 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" data-test="seller-store-switcher">
    <p class="text-[11px] font-semibold uppercase tracking-wider text-zinc-500">Working in</p>
    @if ($stores->count() === 1)
        <p class="mt-1 truncate text-sm font-semibold">{{ $stores->first()['store']->name }}</p>
    @else
        <div class="mt-1 space-y-1">
            @foreach ($stores as $entry)
                <form method="POST" action="{{ route('seller.stores.select', $entry['store']->id) }}">
                    @csrf
                    <button type="submit" @class([
                        'flex w-full items-center justify-between gap-2 rounded-md px-2 py-1 text-left text-sm',
                        'bg-zinc-100 font-semibold dark:bg-zinc-800' => $current?->id === $entry['store']->id,
                        'text-zinc-600 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-zinc-800/60' => $current?->id !== $entry['store']->id,
                    ]) @if ($current?->id === $entry['store']->id) aria-current="true" @endif>
                        <span class="truncate">{{ $entry['store']->name }}</span>
                        <span class="shrink-0 text-xs text-zinc-500">{{ $entry['role']->label() }}</span>
                    </button>
                </form>
            @endforeach
        </div>
    @endif
</div>

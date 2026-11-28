{{-- A home page section of product cards: a heading, an optional "view all" link and up to eight cards. --}}
@props([
    'id',
    'title',
    'subtitle' => null,
    'products',
    // Approved-only review summaries keyed by product id
    'summaries',
    'viewAllUrl' => null,
    'viewAllLabel' => 'View all',
])

@if ($products->isNotEmpty())
    <section aria-labelledby="{{ $id }}" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="mb-4 flex items-end justify-between gap-4 sm:mb-5">
            <div>
                <h2 id="{{ $id }}" class="text-lg font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">{{ $title }}</h2>
                @if ($subtitle)
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400 sm:text-sm">{{ $subtitle }}</p>
                @endif
            </div>
            @if ($viewAllUrl)
                <a href="{{ $viewAllUrl }}" wire:navigate class="shrink-0 text-xs font-semibold text-amber-600 hover:text-amber-700 dark:text-amber-400 sm:text-sm">
                    {{ $viewAllLabel }} →
                </a>
            @endif
        </div>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-5 lg:grid-cols-4">
            @foreach ($products as $product)
                <x-product-card
                    :product="$product"
                    :summary="$summaries->get($product->id)"
                    heading-tag="h3"
                    sizes="(min-width: 1280px) 300px, (min-width: 1024px) 25vw, (min-width: 640px) 33vw, 50vw"
                />
            @endforeach
        </div>
    </section>
@endif

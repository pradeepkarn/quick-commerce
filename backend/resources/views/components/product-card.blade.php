{{--
    Storefront product card: the catalog grid and the home page rows share it so they always look alike.
    Expects the product with brand, live images and buyBoxListing.sellerProfile / .variant loaded.
--}}
@props([
    'product',
    // Approved-only review summary (ReviewSummary) or null
    'summary' => null,
    // Load eagerly and first: only for cards in the first visible row
    'eager' => false,
    'sizes' => '(min-width: 1280px) 240px, (min-width: 1024px) 25vw, (min-width: 640px) 33vw, 50vw',
    // h2 in the catalog grid; h3 under a home page section heading
    'headingTag' => 'h2',
])

@php
    $primaryImg = $product->images->first(fn ($img) => $img->is_primary && $img->status === \App\Enums\ProductImageStatus::Live)
        ?? $product->images->first();
    $buyBox = $product->buyBoxListing;
    $variantUpid = $buyBox?->variant?->upid;
@endphp

<div class="group relative flex flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white transition hover:shadow-md dark:border-zinc-800 dark:bg-zinc-900">
    <!-- Clickable Card Link -->
    <a
        href="{{ $variantUpid ? route('product.show', ['slug' => $product->slug, 'upid' => $variantUpid]) : '#' }}"
        class="flex flex-col h-full"
        wire:navigate
    >
        <!-- Image Container: the aspect-square box reserves the space -->
        <div class="relative aspect-square w-full overflow-hidden bg-zinc-100 dark:bg-zinc-800">
            <img
                src="{{ $primaryImg?->url(640) ?? asset('storage/products/placeholder.svg') }}"
                @if ($primaryImg?->srcset())
                    srcset="{{ $primaryImg->srcset() }}"
                    sizes="{{ $sizes }}"
                @endif
                alt="{{ $product->title }}"
                class="h-full w-full object-cover object-center transition duration-300 group-hover:scale-105"
                @if ($eager)
                    fetchpriority="high"
                @else
                    loading="lazy"
                @endif
                decoding="async"
            />

            <!-- Badges -->
            <div class="absolute top-2 left-2 flex flex-col gap-1 items-start sm:top-2.5 sm:left-2.5">
                @if (! $product->in_stock)
                    <span class="inline-flex items-center rounded-md bg-zinc-900/90 px-2 py-0.5 text-[11px] font-semibold text-white backdrop-blur-xs">
                        Out of stock
                    </span>
                @elseif ($product->discount_percent && $product->discount_percent > 0)
                    <span class="inline-flex items-center rounded-md bg-emerald-600 px-2 py-0.5 text-[11px] font-semibold text-white shadow-2xs">
                        {{ $product->discount_percent }}% OFF
                    </span>
                @endif
                @if ($product->isPersonalised())
                    <x-personalise-badge />
                @endif
            </div>
        </div>

        <!-- Card Content -->
        <div class="flex flex-1 flex-col p-2.5 sm:p-4">
            <!-- Brand Name -->
            <p class="truncate text-[10px] font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400 mb-1 sm:text-[11px]">
                {{ $product->brand?->name ?? 'Brand' }}
            </p>

            <!-- Product Title -->
            <{{ $headingTag }} class="text-[13px] font-medium text-zinc-900 dark:text-white line-clamp-2 leading-snug group-hover:text-amber-600 dark:group-hover:text-amber-400 transition mb-2 sm:text-sm">
                {{ $product->title }}
            </{{ $headingTag }}>

            <!-- Review Rating Badge -->
            @if ($summary && $summary->rating_count > 0)
                <div class="mb-2">
                    <x-product-rating-pill :summary="$summary" :show-link="false" />
                </div>
            @endif

            <!-- Sold By Merchant -->
            @if ($buyBox?->sellerProfile)
                <p class="hidden text-[11px] text-zinc-500 dark:text-zinc-400 mb-3 truncate sm:block">
                    Sold by: <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $buyBox->sellerProfile->store_name }}</span>
                </p>
            @endif

            <!-- Price Container -->
            <div class="mt-auto flex flex-wrap items-baseline gap-x-2 pt-2 border-t border-zinc-100 dark:border-zinc-800">
                <span class="text-base font-bold text-zinc-900 dark:text-white sm:text-lg">
                    ₹{{ number_format((int) $product->min_price / 100) }}
                </span>
                @if ($product->buy_box_mrp && $product->buy_box_mrp > $product->min_price)
                    <span class="text-xs text-zinc-400 line-through">
                        ₹{{ number_format((int) $product->buy_box_mrp / 100) }}
                    </span>
                @endif
            </div>
        </div>
    </a>

    <x-wishlist.heart :product-id="$product->id" class="absolute right-2 top-2 z-10" />
</div>

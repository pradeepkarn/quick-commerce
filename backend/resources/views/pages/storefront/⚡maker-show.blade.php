<?php

namespace App\Livewire\Storefront;

use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerListing;
use App\Models\Product;
use App\SEO\SeoData;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A maker's page (docs/prompts/artisan-makers.md, A2): who made the pieces, their story and their products on sale.
 * Only for an active maker shown as an artisan with at least one approved product; otherwise not found.
 */
new #[Layout('layouts.storefront')] class extends Component {
    #[Locked]
    public int $makerId;

    public function mount(string $slug): void
    {
        $maker = Maker::where('slug', $slug)->where('status', Maker::ACTIVE)->where('is_artisan', true)->first();
        abort_unless($maker && MakerListing::where('maker_id', $maker->id)->whereNotNull('approved_at')->exists(), 404);
        $this->makerId = $maker->id;
    }

    #[Computed]
    public function maker(): Maker
    {
        return Maker::findOrFail($this->makerId);
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function products(): Collection
    {
        $productIds = MakerListing::query()->where('maker_id', $this->makerId)->whereNotNull('approved_at')
            ->with('listing.variant')->get()
            ->map(fn (MakerListing $link) => $link->listing?->variant?->product_id)->filter()->unique()->all();

        return Product::query()->whereIn('id', $productIds)
            ->where('qc_status', ProductQcStatus::Approved)
            ->whereNotNull('buy_box_listing_id')
            ->with([
                'brand',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                'buyBoxListing.sellerProfile',
                'buyBoxListing.variant',
            ])
            ->get();
    }

    public function seo(): SeoData
    {
        $maker = $this->maker;
        $name = $maker->group_name ?: $maker->name;

        return SeoData::make(
            title: "Handmade by {$name} | ".brand_name(),
            description: Str::limit(trim((string) ($maker->story ?: "{$maker->craft} handmade by {$name}, {$maker->state}.")), 155),
            canonical: route('makers.show', $maker->slug),
            robots: 'index, follow, max-image-preview:large',
        );
    }
}; ?>

@php
    $maker = $this->maker;
    $name = $maker->group_name ?: $maker->name;
@endphp

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8" data-test="maker-page">
    <div class="grid gap-6 md:grid-cols-3 md:items-start">
        @if ($maker->story_photo)
            <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($maker->story_photo) }}" alt="{{ $name }}" class="aspect-[4/3] w-full rounded-2xl object-cover md:col-span-1">
        @endif
        <div class="{{ $maker->story_photo ? 'md:col-span-2' : 'md:col-span-3' }}">
            <p class="text-xs font-bold uppercase tracking-wider text-amber-700 dark:text-amber-400">Handmade by</p>
            <h1 class="mt-1 text-3xl font-black tracking-tight text-zinc-900 dark:text-white">{{ $name }}</h1>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $maker->craft }} · {{ $maker->district ? $maker->district.', ' : '' }}{{ $maker->state }}</p>
            @if ($maker->story)
                <div class="mt-4 max-w-2xl space-y-3 text-sm leading-relaxed text-zinc-700 dark:text-zinc-300">
                    @foreach (preg_split('/\R{2,}/', trim($maker->story)) ?: [] as $paragraph)
                        <p>{{ $paragraph }}</p>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    @if ($this->products->isNotEmpty())
        <h2 class="mt-10 text-xl font-bold text-zinc-900 dark:text-white">Their pieces</h2>
        <div class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            @foreach ($this->products as $product)
                <x-product-card :product="$product" heading-tag="h3" />
            @endforeach
        </div>
    @endif
</div>

<?php

namespace App\Livewire\Storefront;

use App\Catalog\Models\ProductVideo;
use App\Catalog\Services\ReelEngagementService;
use App\Catalog\Services\HomeFocus;
use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentPage;
use App\Content\Services\PageResolver;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Insights\VisitorTracker;
use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Reviews\Services\ReviewSummaryService;
use App\SEO\Schema\OrganizationSchema;
use App\SEO\SeoData;
use App\SEO\Services\SeoDefaults;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * The home page: the admin's published CMS sections (hero, banners) on top, then sections built from the store's
 * own live data, so it always shows what is really on sale here. Every link stays on this site.
 */
new #[Layout('layouts.storefront')] class extends Component {
    /** The product whose reel a shared /watch/{product} link opens (null on the plain home page). */
    #[\Livewire\Attributes\Locked]
    public ?int $watch = null;

    public function mount(?int $reel = null): void
    {
        if ($reel === null) {
            return;
        }

        // A reel that is no longer shown: just the home page
        if (! $this->reels->contains('product_id', $reel)) {
            $this->redirect(route('home'));

            return;
        }

        $this->watch = $reel;
    }

    #[Computed]
    public function page()
    {
        return ContentPage::query()
            ->where('type', PageType::Home)
            ->where('status', PageStatus::Published)
            ->first();
    }

    #[Computed]
    public function resolvedPage()
    {
        $page = $this->page;
        if (! $page) {
            return null;
        }

        return app(PageResolver::class)->resolve($page, 'storefront');
    }

    /**
     * Top-level categories that have something on sale, each with its product count and one product photo.
     *
     * @return Collection<int, array{name: string, url: string, count: int, image: ?\App\Models\ProductImage}>
     */
    #[Computed]
    public function categoryTiles(): Collection
    {
        $categories = Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        $byId = $categories->keyBy('id');

        // Listed products per category, counted once and rolled up to each top-level category
        $counts = $this->listed()
            ->join('verticals', 'verticals.id', '=', 'products.vertical_id')
            ->groupBy('verticals.category_id')
            ->selectRaw('verticals.category_id as category_id, COUNT(*) as total')
            ->pluck('total', 'category_id');

        $rootOf = function (int $id) use ($byId): ?int {
            $seen = 0;
            while (($category = $byId->get($id)) && $category->parent_id && $seen++ < 10) {
                $id = $category->parent_id;
            }

            return $byId->has($id) ? $id : null;
        };

        $totals = [];
        $leafIdsByRoot = [];
        foreach ($counts as $categoryId => $total) {
            $root = $rootOf((int) $categoryId);
            if ($root !== null) {
                $totals[$root] = ($totals[$root] ?? 0) + (int) $total;
                $leafIdsByRoot[$root][] = (int) $categoryId;
            }
        }

        return $categories
            ->filter(fn (Category $c) => $c->parent_id === null && ($totals[$c->id] ?? 0) > 0)
            ->take(8)
            ->map(function (Category $category) use ($totals, $leafIdsByRoot) {
                $cover = $this->listed()
                    ->whereHas('vertical', fn ($q) => $q->whereIn('category_id', $leafIdsByRoot[$category->id]))
                    ->whereHas('images', fn ($q) => $q->where('status', ProductImageStatus::Live))
                    ->with(['images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderByDesc('is_primary')->orderBy('sort_order')])
                    ->orderByDesc('in_stock')
                    ->orderByDesc('id')
                    ->first();

                return [
                    'name' => $category->name,
                    'url' => route('products.index', ['category' => $category->slug], false),
                    'count' => $totals[$category->id],
                    'image' => $cover?->images->first(),
                ];
            })
            ->values();
    }

    /**
     * In-stock products with the biggest discounts.
     */
    #[Computed]
    public function deals(): Collection
    {
        return $this->listedWithCardData()
            ->where('in_stock', true)
            ->where('discount_percent', '>', 0)
            ->orderByDesc('discount_percent')
            ->orderByDesc('id')
            ->limit(8)
            ->get();
    }

    /**
     * The newest in-stock products not already shown as deals.
     */
    #[Computed]
    public function newArrivals(): Collection
    {
        return $this->listedWithCardData()
            ->where('in_stock', true)
            ->whereNotIn('id', $this->deals->pluck('id'))
            ->orderByDesc('id')
            ->limit(8)
            ->get();
    }

    /**
     * Best-rated in-stock products (approved reviews only, 4 stars and up), best first.
     */
    #[Computed]
    public function topRated(): Collection
    {
        if (! config('reviews.enabled', true)) {
            return collect();
        }

        $ids = app(ReviewSummaryService::class)->topRatedProductIds(24);
        if ($ids === []) {
            return collect();
        }

        $rank = array_flip($ids);

        return $this->listedWithCardData()
            ->where('in_stock', true)
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (Product $p) => $rank[$p->id])
            ->take(8)
            ->values();
    }

    /**
     * Approved sellers with something on sale, most listings first, with where they ship from and their rating.
     *
     * @return Collection<int, array{seller: SellerProfile, listings: int, rating: ?array{average: float, count: int}}>
     */
    #[Computed]
    public function sellers(): Collection
    {
        $sellers = SellerProfile::query()
            ->where('status', SellerStatus::Approved->value)
            ->whereNotNull('store_slug')
            ->whereHas('listings', fn ($q) => $q->where('status', ListingStatus::Active)->declarationsMet())
            ->withCount(['listings' => fn ($q) => $q->where('status', ListingStatus::Active)->declarationsMet()])
            ->orderByDesc('listings_count')
            ->orderBy('store_name')
            ->limit(6)
            ->get();

        $ratings = config('reviews.enabled', true)
            ? app(ReviewSummaryService::class)->ratingsForSellers($sellers->pluck('id')->all())
            : collect();

        return $sellers->map(fn (SellerProfile $seller) => [
            'seller' => $seller,
            'listings' => (int) $seller->listings_count,
            'rating' => $ratings->get($seller->id),
        ]);
    }

    /**
     * "Watch and shop" (docs/prompts/product-videos.md, V3): the newest approved videos of products on sale, one per
     * product, up to 12. The row shows only with 3 or more.
     *
     * @return Collection<int, ProductVideo>
     */
    #[Computed]
    public function reels(): Collection
    {
        $videos = ProductVideo::query()
            ->shown()
            ->whereNotNull('poster_path')
            ->whereIn('product_id', $this->listed()->select('products.id'))
            ->with('product.buyBoxListing.variant')
            ->latest('id')
            ->limit(24)
            ->get()
            ->unique('product_id')
            ->take(12)
            ->values();

        return $videos->count() >= 3 ? $videos : collect();
    }

    /**
     * Likes, shares and approved comments for the row's videos, and which the visitor liked (V3b).
     *
     * @return array{counts: array<int, array{likes: int, shares: int, comments: int}>, liked: list<int>}
     */
    #[Computed]
    public function reelEngagement(): array
    {
        $ids = $this->reels->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $engagement = app(ReelEngagementService::class);

        return ['counts' => $engagement->counts($ids), 'liked' => $engagement->likedIds($ids)];
    }

    /**
     * Like a reel or take the like back (signed in or not).
     *
     * @return array{liked: bool, likes: int}
     */
    #[Renderless]
    public function reelLike(int $videoId, ReelEngagementService $engagement): array
    {
        $video = $this->reelVideo($videoId);
        if ($video === null || ! RateLimiter::attempt('reel-like:'.request()->ip(), 120, fn () => true, 3600)) {
            return ['liked' => false, 'likes' => 0];
        }

        $liked = $engagement->toggleLike($video);

        return ['liked' => $liked, 'likes' => $engagement->counts([$video->id])[$video->id]['likes']];
    }

    /**
     * A reel was shared: where to (device sheet, WhatsApp, ...).
     */
    #[Renderless]
    public function reelShare(int $videoId, string $medium, ReelEngagementService $engagement): int
    {
        $video = $this->reelVideo($videoId);
        if ($video === null) {
            return 0;
        }
        if (RateLimiter::attempt('reel-share:'.request()->ip().':'.$video->id, 10, fn () => true, 3600)) {
            $engagement->recordShare($video, $medium);
        }

        return $engagement->counts([$video->id])[$video->id]['shares'];
    }

    /**
     * The comment panel: approved comments and the viewer's own waiting ones.
     *
     * @return array{comments: list<array<string, mixed>>, count: int}
     */
    #[Renderless]
    public function reelComments(int $videoId, ReelEngagementService $engagement): array
    {
        $video = $this->reelVideo($videoId);

        return $video === null ? ['comments' => [], 'count' => 0] : $this->commentPanel($video, $engagement);
    }

    /**
     * Post a comment (signed-in customers only); it waits for admin approval.
     *
     * @return array{comments: list<array<string, mixed>>, count: int, error: ?string}
     */
    #[Renderless]
    public function reelComment(int $videoId, string $body, ReelEngagementService $engagement): array
    {
        $video = $this->reelVideo($videoId);
        $user = auth()->guard('web')->user();
        if ($video === null || ! $user instanceof \App\Models\User) {
            return ['comments' => [], 'count' => 0, 'error' => 'Sign in to comment.'];
        }

        $error = null;
        try {
            $engagement->postComment($user, $video, $body);
        } catch (ValidationException $e) {
            $error = (string) collect($e->errors())->flatten()->first();
        }

        return [...$this->commentPanel($video, $engagement), 'error' => $error];
    }

    /**
     * @return array{comments: list<array<string, mixed>>, count: int}
     */
    #[Renderless]
    public function reelDeleteComment(int $videoId, int $commentId, ReelEngagementService $engagement): array
    {
        $video = $this->reelVideo($videoId);
        $user = auth()->guard('web')->user();
        if ($video === null || ! $user instanceof \App\Models\User) {
            return ['comments' => [], 'count' => 0];
        }

        $engagement->deleteOwnComment($user, $commentId);

        return $this->commentPanel($video, $engagement);
    }

    /**
     * "Sign in to comment": sign in, then come back to the same reel.
     */
    public function reelSignIn(int $productId): void
    {
        session()->put('url.intended', route('home').'#watch='.$productId);
        $this->redirect(route('login'));
    }

    protected function reelVideo(int $videoId): ?ProductVideo
    {
        return $this->reels->firstWhere('id', $videoId);
    }

    /**
     * @return array{comments: list<array<string, mixed>>, count: int}
     */
    protected function commentPanel(ProductVideo $video, ReelEngagementService $engagement): array
    {
        $viewer = auth()->guard('web')->user();
        $viewer = $viewer instanceof \App\Models\User ? $viewer : null;

        return [
            'comments' => $engagement->comments($video, $viewer)->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->authorName(),
                'body' => $c->body,
                'when' => $c->created_at?->diffForHumans(short: true),
                'status' => $c->status->value,
                'label' => $c->status->label(),
                'mine' => $viewer !== null && $c->user_id === $viewer->id,
            ])->values()->all(),
            'count' => $engagement->counts([$video->id])[$video->id]['comments'],
        ];
    }

    /**
     * A "Watch and shop" video played for 2 seconds (Visitor insights, only when the visitor allowed it).
     */
    public function videoPlayed(int $productId, VisitorTracker $tracker): void
    {
        if ($this->reels->contains('product_id', $productId)) {
            $tracker->record('video_play', 'product', $productId);
        }
    }

    /**
     * Approved-only review summaries for every product card on the page.
     */
    #[Computed]
    public function productSummaries(): Collection
    {
        if (! config('reviews.enabled', true)) {
            return collect();
        }

        $ids = $this->lampFocus
            ? $this->lampNew->concat($this->lampBudget)->concat($this->lampPersonalised)->pluck('id')->unique()->all()
            : $this->deals->concat($this->newArrivals)->concat($this->topRated)->pluck('id')->unique()->all();

        return app(ReviewSummaryService::class)->getSummariesForProducts($ids);
    }

    /**
     * Headline numbers for the welcome banner.
     *
     * @return array{products: int, sellers: int}
     */
    #[Computed]
    public function storeTotals(): array
    {
        return [
            'products' => $this->listed()->count(),
            'sellers' => SellerProfile::query()
                ->where('status', SellerStatus::Approved->value)
                ->whereHas('listings', fn ($q) => $q->where('status', ListingStatus::Active)->declarationsMet())
                ->count(),
        ];
    }

    /**
     * Products the storefront lists: QC-approved with a live buy-box listing (the catalog's own rule).
     *
     * @return Builder<Product>
     */
    protected function listed(): Builder
    {
        return Product::query()
            ->where('products.qc_status', ProductQcStatus::Approved)
            ->whereNotNull('products.buy_box_listing_id');
    }

    /**
     * @return Builder<Product>
     */
    protected function listedWithCardData(): Builder
    {
        return $this->listed()->with([
            'brand',
            'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
            'buyBoxListing.sellerProfile',
            'buyBoxListing.variant',
        ]);
    }

    // --- Lamp-focused home page (docs/prompts/home-lamps.md) ---

    #[Computed]
    public function lampFocus(): bool
    {
        return app(HomeFocus::class)->enabled();
    }

    /**
     * @return array{count: int, from: int|null}
     */
    #[Computed]
    public function lampStats(): array
    {
        $onSale = app(HomeFocus::class)->onSale();

        return [
            'count' => (clone $onSale)->count(),
            'from' => ($min = (clone $onSale)->where('in_stock', true)->min('min_price')) !== null ? (int) ceil($min / 100) : null,
        ];
    }

    /**
     * The collections as tiles: title, line, how many, one product photo and the link.
     *
     * A product can sit in several collections (a plug-in lamp that also changes colour), so each tile takes the
     * photo of its newest product that no earlier tile has used; only when it has no other does a photo repeat.
     *
     * @return list<array{key: string, title: string, line: string, count: int, image: ?\App\Models\ProductImage, url: string}>
     */
    #[Computed]
    public function lampCollections(): array
    {
        $collections = app(HomeFocus::class)->collections();
        // The newest few of each collection are enough to find one unused photo per tile
        $candidates = array_map(fn (array $c) => array_slice($c['ids'], 0, count($collections) + 1), $collections);
        $images = \App\Models\ProductImage::query()
            ->whereIn('product_id', array_values(array_unique(array_merge(...array_values($candidates)))))
            ->whereNull('product_variant_id')
            ->where('status', ProductImageStatus::Live)
            ->orderByDesc('is_primary')->orderBy('sort_order')
            ->get()->unique('product_id')->keyBy('product_id');

        $tiles = [];
        $used = [];
        foreach ($collections as $key => $collection) {
            $withPhoto = array_values(array_filter($candidates[$key], fn (int $id) => $images->has($id)));
            $coverId = collect($withPhoto)->first(fn (int $id) => ! isset($used[$id])) ?? ($withPhoto[0] ?? null);
            if ($coverId !== null) {
                $used[$coverId] = true;
            }

            $tiles[] = [
                'key' => $key,
                'title' => $collection['title'],
                'line' => $collection['line'],
                'count' => count($collection['ids']),
                'image' => $coverId !== null ? $images->get($coverId) : null,
                'url' => route('products.index', ['collection' => $key], false),
            ];
        }

        return $tiles;
    }

    #[Computed]
    public function lampNew(): Collection
    {
        return $this->lamps()->where('products.in_stock', true)->orderByDesc('products.id')->limit(8)->get();
    }

    /**
     * The lamps on sale, with what a product card shows.
     *
     * @return Builder<Product>
     */
    protected function lamps(): Builder
    {
        return app(HomeFocus::class)->onSale()->with([
            'brand',
            'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
            'buyBoxListing.sellerProfile',
            'buyBoxListing.variant',
        ]);
    }

    #[Computed]
    public function lampBudget(): Collection
    {
        return $this->lamps()->where('products.in_stock', true)->where('products.min_price', '<=', 29900)
            ->orderBy('min_price')->orderByDesc('id')->limit(8)->get();
    }

    #[Computed]
    public function lampPersonalised(): Collection
    {
        $ids = app(HomeFocus::class)->idsFor('personalised') ?? [];
        if ($ids === []) {
            return collect();
        }

        return $this->lamps()->where('in_stock', true)->whereIn('products.id', $ids)->orderByDesc('products.id')->limit(8)->get();
    }

    #[Computed]
    public function seo(): SeoData
    {
        $resolved = $this->resolvedPage;
        // Without an SEO title the home page is titled by the site name alone, not "Home - {site}".
        $title = $resolved?->seoTitle ?: null;
        $desc = $resolved?->seoDescription ?: app(SeoDefaults::class)->homeDescription();

        $ogImage = null;
        if ($resolved) {
            foreach ($resolved->sections as $sec) {
                foreach ($sec->items as $it) {
                    if ($it->desktopMedia?->url) {
                        $ogImage = url($it->desktopMedia->url);
                        break 2;
                    }
                }
            }
        }

        // A shared reel: its own title and poster for link previews; the product page is the page to index
        $reel = $this->watch !== null ? $this->reels->firstWhere('product_id', $this->watch) : null;
        if ($reel !== null) {
            $product = $reel->product;
            $upid = $product->buyBoxListing?->variant?->upid;

            return SeoData::make(
                title: $product->title.' (video)',
                description: \Illuminate\Support\Str::limit((string) (\App\SEO\Schema\JsonLd::text($product->description) ?? $desc), 155),
                canonical: $upid ? route('product.show', ['slug' => $product->slug, 'upid' => $upid]) : url('/'),
                robots: 'noindex, follow',
                ogType: 'video.other',
                ogImage: $reel->posterUrl(),
                ogImageAlt: $product->title,
            );
        }

        return SeoData::make(
            title: $title,
            description: $desc,
            canonical: url('/'),
            robots: 'index, follow, max-image-preview:large',
            ogType: 'website',
            ogImage: $ogImage,
            schema: [OrganizationSchema::build()],
        );
    }
}; ?>

@php
    $hasCms = $this->resolvedPage && count($this->resolvedPage->sections) > 0;
    $returnDays = (int) config('returns.default_return_window_days', 7);
    $codLimit = (int) config('shipping.cod_max_limit_inr', 49999);
    $totals = $this->storeTotals;
@endphp

<div class="pb-12 sm:pb-16">
    @if ($hasCms)
        {{-- Every page needs one h1. Sections use h2, so unless a rich-text section writes its own, give the page an invisible one. --}}
        @unless (collect($this->resolvedPage->sections)->contains(fn ($s) => str_contains($s->settings['rendered_html'] ?? '', '<h1')))
            <h1 class="sr-only">{{ $this->resolvedPage->seoTitle ?: brand_name() }}</h1>
        @endunless
        <div class="space-y-10 sm:space-y-14 pt-6 sm:pt-8">
            @foreach ($this->resolvedPage->sections as $section)
                @php
                    $visClass = match ($section->visibility) {
                        'desktop' => 'hidden md:block',
                        'mobile' => 'block md:hidden',
                        default => 'block',
                    };
                @endphp
                <section class="{{ $visClass }}" data-section-type="{{ $section->type }}">
                    <x-dynamic-component :component="'content.sections.'.str_replace('_', '-', $section->type)" :section="$section" />
                </section>
            @endforeach
        </div>
    @else
        <!-- Welcome banner, shown until a CMS home page is published -->
        <section class="border-b border-zinc-200 bg-gradient-to-b from-amber-50 to-white dark:border-zinc-800 dark:from-zinc-900 dark:to-zinc-950">
            <div class="max-w-7xl mx-auto px-4 py-10 text-center sm:px-6 sm:py-16 lg:px-8">
                <p class="text-xs font-bold uppercase tracking-wider text-amber-700 dark:text-amber-400">Welcome to {{ brand_name() }}</p>
                <h1 class="mx-auto mt-3 max-w-2xl text-3xl font-black leading-tight tracking-tight text-zinc-900 dark:text-white sm:text-5xl">
                    Shop from verified sellers across India
                </h1>
                <p class="mx-auto mt-4 max-w-xl text-sm text-zinc-600 dark:text-zinc-400 sm:text-base">
                    @if ($totals['products'] > 0)
                        {{ number_format($totals['products']) }} {{ Str::plural('product', $totals['products']) }} from {{ $totals['sellers'] }} {{ Str::plural('seller', $totals['sellers']) }}.
                    @endif
                    Pay in cash when your order arrives, with {{ $returnDays }}-day returns on eligible items.
                </p>
                <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                    <a href="{{ route('products.index') }}" wire:navigate class="rounded-xl bg-zinc-900 px-6 py-3 text-sm font-bold text-white shadow-xs transition hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100">
                        Browse all products
                    </a>
                    <a href="{{ route('products.index', ['sort' => 'discount_desc']) }}" wire:navigate class="rounded-xl border border-zinc-300 bg-white px-6 py-3 text-sm font-bold text-zinc-700 shadow-xs transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700">
                        See today's deals
                    </a>
                </div>
            </div>
        </section>
    @endif

    <div class="mt-8 space-y-12 sm:mt-10 sm:space-y-16">
        @if ($this->lampFocus)
            @php($stats = $this->lampStats)
            {{-- Lamp intro (docs/prompts/home-lamps.md): live numbers only --}}
            <section aria-labelledby="home-lamps" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8" data-test="home-lamps-intro">
                <div class="overflow-hidden rounded-2xl border border-amber-200 bg-gradient-to-br from-amber-50 via-white to-orange-50 p-6 sm:p-10 dark:border-amber-900/40 dark:from-zinc-900 dark:via-zinc-900 dark:to-amber-950/30">
                    <p class="text-xs font-bold uppercase tracking-wider text-amber-700 dark:text-amber-400">Acrylic LED lamps</p>
                    <h2 id="home-lamps" class="mt-2 max-w-2xl text-2xl font-black leading-tight tracking-tight text-zinc-900 dark:text-white sm:text-4xl">
                        Soft light, made to be given
                    </h2>
                    <p class="mt-3 max-w-xl text-sm text-zinc-600 dark:text-zinc-300 sm:text-base">
                        An engraved acrylic panel that glows on an LED base. For a bedroom corner, a study table or a pooja shelf,
                        and a gift that people keep.
                        @if ($stats['count'] > 0)
                            {{ number_format($stats['count']) }} designs{{ $stats['from'] ? ', from ₹'.number_format($stats['from']) : '' }}.
                        @endif
                    </p>
                    <div class="mt-6 flex flex-wrap gap-3">
                        <a href="{{ route('products.index') }}" wire:navigate class="rounded-xl bg-zinc-900 px-6 py-3 text-sm font-bold text-white shadow-xs transition hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100">
                            Shop all lamps
                        </a>
                        @if (collect($this->lampCollections)->contains('key', 'personalised'))
                            <a href="{{ route('products.index', ['collection' => 'personalised']) }}" wire:navigate class="rounded-xl border border-zinc-300 bg-white px-6 py-3 text-sm font-bold text-zinc-800 shadow-xs transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700">
                                Make one personal
                            </a>
                            <a href="{{ route('personalised-lamps') }}" wire:navigate class="px-2 py-3 text-sm font-semibold text-amber-700 hover:underline dark:text-amber-400">
                                How personalisation works →
                            </a>
                        @endif
                    </div>
                </div>
            </section>

            {{-- Collections, worked out from the products --}}
            @if ($this->lampCollections !== [])
                <section aria-labelledby="home-collections" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8" data-test="home-collections">
                    <div class="mb-4 sm:mb-5">
                        <h2 id="home-collections" class="text-lg font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">Find the right lamp</h2>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400 sm:text-sm">Pick by who it is for, or how it lights up.</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-5">
                        @foreach ($this->lampCollections as $tile)
                            <a href="{{ $tile['url'] }}" wire:navigate class="group overflow-hidden rounded-xl border border-zinc-200 bg-white transition hover:border-amber-400 hover:shadow-md dark:border-zinc-800 dark:bg-zinc-900">
                                <div class="aspect-[4/3] overflow-hidden bg-zinc-100 dark:bg-zinc-800">
                                    @if ($tile['image'])
                                        <img src="{{ $tile['image']->url(640) }}" @if ($tile['image']->srcset()) srcset="{{ $tile['image']->srcset() }}" sizes="(min-width: 1024px) 400px, (min-width: 640px) 33vw, 50vw" @endif
                                             alt="" loading="lazy" decoding="async" class="size-full object-cover transition duration-300 group-hover:scale-105" />
                                    @endif
                                </div>
                                <div class="p-3 sm:p-4">
                                    <h3 class="text-sm font-bold text-zinc-900 group-hover:text-amber-600 dark:text-white dark:group-hover:text-amber-400 sm:text-base">{{ $tile['title'] }}</h3>
                                    <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ $tile['line'] }} · {{ $tile['count'] }} designs</p>
                                </div>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif
        @endif

        <!-- Why shop here: only promises the store actually keeps -->
        <section aria-label="Why shop with {{ brand_name() }}" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <ul class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                @foreach ([
                    ['title' => 'Cash on delivery', 'text' => 'Pay when your order arrives, up to ₹'.number_format($codLimit).'.', 'icon' => 'M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0zm3 0h.008v.008H18V10.5zm-12 0h.008v.008H6V10.5z'],
                    ['title' => $returnDays.'-day returns', 'text' => 'Return eligible items within '.$returnDays.' days of delivery.', 'icon' => 'M9 15L3 9m0 0l6-6M3 9h12a6 6 0 010 12h-3'],
                    ['title' => 'Verified sellers', 'text' => 'Every seller is checked before they can list.', 'icon' => 'M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z'],
                    ['title' => 'Help when you need it', 'text' => 'Raise a support request or contact our grievance officer.', 'icon' => 'M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z', 'url' => route('grievance-officer', [], false)],
                ] as $promise)
                    <li class="flex gap-3 rounded-xl border border-zinc-200 bg-white p-3 dark:border-zinc-800 dark:bg-zinc-900 sm:p-4">
                        <svg class="h-6 w-6 shrink-0 text-amber-600 dark:text-amber-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $promise['icon'] }}" />
                        </svg>
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                                @isset($promise['url'])
                                    <a href="{{ $promise['url'] }}" wire:navigate class="hover:text-amber-600 dark:hover:text-amber-400">{{ $promise['title'] }}</a>
                                @else
                                    {{ $promise['title'] }}
                                @endisset
                            </p>
                            <p class="mt-0.5 hidden text-xs text-zinc-500 dark:text-zinc-400 sm:block">{{ $promise['text'] }}</p>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>

        @if ($this->lampFocus)
            <x-home.product-row id="home-lamps-new" title="New lamp designs" subtitle="Just added by our sellers."
                :products="$this->lampNew" :summaries="$this->productSummaries" :view-all-url="route('products.index', ['sort' => 'newest'], false)" />

            {{-- Recently viewed, picked for you, popular (docs/prompts/visitor-insights.md, T3) --}}
            <livewire:recommendations spot="home" lazy />

            <x-home.product-row id="home-lamps-budget" title="Gifts under ₹299" subtitle="Small price, big smile."
                :products="$this->lampBudget" :summaries="$this->productSummaries" :view-all-url="route('products.index', ['max_price' => 299], false)" />

            <x-home.watch-and-shop :videos="$this->reels" :engagement="$this->reels->isNotEmpty() ? $this->reelEngagement : null" :initial="$watch" />

            <x-home.product-row id="home-lamps-personal" title="Personalised lamps" subtitle="Add a name or a photo and it is made for you."
                :products="$this->lampPersonalised" :summaries="$this->productSummaries" :view-all-url="route('products.index', ['collection' => 'personalised'], false)" />

            {{-- Why our lamps: only what the products show --}}
            <section aria-labelledby="home-why-lamps" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8" data-test="home-why-lamps">
                <h2 id="home-why-lamps" class="mb-4 text-lg font-bold tracking-tight text-zinc-900 dark:text-white sm:mb-5 sm:text-2xl">Why people love these lamps</h2>
                <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ([
                        ['Engraved acrylic', 'The design is etched into a clear panel, so it glows when the base lights up.'],
                        ['Warm or colourful', 'Most give a warm white glow; some change colour.'],
                        ['Made personal', 'Selected designs take a name or a photo you choose.'],
                        ['Easy to gift', 'For birthdays, anniversaries, festivals and house-warmings.'],
                    ] as [$title, $text])
                        <li class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                            <p class="text-sm font-semibold text-zinc-900 dark:text-white">{{ $title }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $text }}</p>
                        </li>
                    @endforeach
                </ul>
            </section>
        @else
        <!-- Shop by category: real categories with what is on sale in each -->
        @if ($this->categoryTiles->isNotEmpty())
            <section aria-labelledby="home-categories" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-4 flex items-end justify-between gap-4 sm:mb-5">
                    <h2 id="home-categories" class="text-lg font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">Shop by category</h2>
                    <a href="{{ route('products.index') }}" wire:navigate class="shrink-0 text-xs font-semibold text-amber-600 hover:text-amber-700 dark:text-amber-400 sm:text-sm">All products →</a>
                </div>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 sm:gap-5">
                    @foreach ($this->categoryTiles as $tile)
                        <a href="{{ $tile['url'] }}" wire:navigate class="group flex items-center gap-3 rounded-xl border border-zinc-200 bg-white p-2.5 transition hover:border-amber-400 hover:shadow-sm dark:border-zinc-800 dark:bg-zinc-900 sm:p-3">
                            <div class="size-14 shrink-0 overflow-hidden rounded-lg bg-zinc-100 dark:bg-zinc-800 sm:size-16">
                                @if ($tile['image'])
                                    <img src="{{ $tile['image']->url(320) }}" alt="" width="64" height="64" loading="lazy" decoding="async" class="size-full object-cover transition duration-300 group-hover:scale-105" />
                                @else
                                    <span class="flex size-full items-center justify-center text-lg font-black text-amber-600">{{ Str::upper(Str::substr($tile['name'], 0, 1)) }}</span>
                                @endif
                            </div>
                            <div class="min-w-0">
                                <h3 class="line-clamp-2 text-sm font-semibold leading-snug text-zinc-900 group-hover:text-amber-600 dark:text-white dark:group-hover:text-amber-400">{{ $tile['name'] }}</h3>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ number_format($tile['count']) }} {{ Str::plural('product', $tile['count']) }}</p>
                            </div>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif


        <x-home.product-row
            id="home-new"
            title="New arrivals"
            subtitle="Just added by our sellers."
            :products="$this->newArrivals"
            :summaries="$this->productSummaries"
            :view-all-url="route('products.index', ['sort' => 'newest'], false)"
        />

        <x-home.watch-and-shop :videos="$this->reels" :engagement="$this->reels->isNotEmpty() ? $this->reelEngagement : null" :initial="$watch" />

        {{-- Recently viewed, picked for you, popular (docs/prompts/visitor-insights.md, T3) --}}
        <livewire:recommendations spot="home" lazy />

        <x-home.product-row
            id="home-deals"
            title="Today's best deals"
            subtitle="The biggest discounts on items in stock right now."
            :products="$this->deals"
            :summaries="$this->productSummaries"
            :view-all-url="route('products.index', ['sort' => 'discount_desc'], false)"
            view-all-label="All deals"
        />


        <x-home.product-row
            id="home-top-rated"
            title="Top rated by customers"
            subtitle="Rated 4 stars and above in verified reviews."
            :products="$this->topRated"
            :summaries="$this->productSummaries"
        />

        <!-- Sellers: who sells here and where they ship from -->
        @if ($this->sellers->isNotEmpty())
            <section aria-labelledby="home-sellers" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-4 sm:mb-5">
                    <h2 id="home-sellers" class="text-lg font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">Meet our sellers</h2>
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400 sm:text-sm">Independent businesses shipping to you from across India.</p>
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-5 lg:grid-cols-3">
                    @foreach ($this->sellers as $entry)
                        @php($seller = $entry['seller'])
                        <a href="{{ route('sellers.show', ['slug' => $seller->store_slug], false) }}" wire:navigate class="group flex items-center gap-3 rounded-xl border border-zinc-200 bg-white p-3 transition hover:border-amber-400 hover:shadow-sm dark:border-zinc-800 dark:bg-zinc-900 sm:p-4">
                            <div class="size-12 shrink-0 overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 sm:size-14">
                                @if ($seller->logo_path)
                                    <img src="{{ asset('storage/'.$seller->logo_path) }}" alt="" width="56" height="56" loading="lazy" decoding="async" class="size-full object-contain p-1" />
                                @else
                                    <span class="flex size-full items-center justify-center bg-amber-50 text-lg font-black text-amber-600 dark:bg-zinc-800">{{ Str::upper(Str::substr($seller->store_name, 0, 1)) }}</span>
                                @endif
                            </div>
                            <div class="min-w-0 flex-1">
                                <h3 class="truncate text-sm font-semibold text-zinc-900 group-hover:text-amber-600 dark:text-white dark:group-hover:text-amber-400">{{ $seller->store_name }}</h3>
                                @if (filled($seller->pickup_city))
                                    <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">Ships from {{ $seller->pickup_city }}{{ filled($seller->pickup_state) ? ', '.$seller->pickup_state : '' }}</p>
                                @endif
                                <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ number_format($entry['listings']) }} {{ Str::plural('listing', $entry['listings']) }}
                                    @if ($entry['rating'])
                                        · <span class="font-semibold text-amber-600 dark:text-amber-400">★ {{ number_format($entry['rating']['average'], 1) }}</span> ({{ $entry['rating']['count'] }})
                                    @endif
                                </p>
                            </div>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif
        @endif

        <!-- Sell here -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col items-start gap-4 rounded-2xl bg-zinc-900 p-6 text-white sm:flex-row sm:items-center sm:justify-between sm:p-8 dark:bg-zinc-800">
                <div>
                    <h2 class="text-lg font-bold sm:text-xl">Sell on {{ brand_name() }}</h2>
                    <p class="mt-1 max-w-xl text-sm text-zinc-300">Reach customers across India. List your products and we bring you the orders, delivery and payouts.</p>
                </div>
                <a href="{{ config('catalog.sell_page_public') ? route('sell') : route('seller.apply') }}" wire:navigate class="shrink-0 rounded-xl bg-amber-500 px-5 py-2.5 text-sm font-bold text-zinc-900 transition hover:bg-amber-400">
                    Start selling
                </a>
            </div>
        </section>
    </div>
</div>

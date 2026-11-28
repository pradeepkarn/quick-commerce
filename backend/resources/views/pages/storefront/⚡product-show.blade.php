<?php

namespace App\Livewire\Storefront;

use App\Catalog\Models\ProductVideo;
use App\Catalog\Services\DeclarationService;
use App\Catalog\Services\ProductVideoService;
use App\Catalog\Support\Countries;
use App\Checkout\Services\CheckoutIntentService;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Insights\VisitorTracker;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\Schema\ProductSchema;
use App\SEO\Schema\VideoSchema;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\SeoData;
use App\SEO\Services\SeoDefaults;
use App\SEO\Services\SeoResolver;
use App\Personalisation\PersonalisationService;
use App\Services\CartService;
use App\Services\ProductBuyBoxService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.storefront')] class extends Component {
    use WithFileUploads;

    public string $slug;
    public string $upid;

    /** @var array<string, string> Made-to-order details typed by the customer, by field key */
    public array $personalisationValues = [];

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null The photo for a made-to-order product */
    public $personalisationPhoto = null;

    public function mount(string $slug, string $upid)
    {
        $this->slug = $slug;
        $this->upid = $upid;

        // Slug-mismatch check: if UPID belongs to an approved variant whose product has a different slug, 301 redirect to canonical URL
        $variant = ProductVariant::where('upid', $this->upid)
            ->where('qc_status', VariantQcStatus::Approved)
            ->with('product')
            ->first();

        if ($variant && $variant->product && $variant->product->qc_status === ProductQcStatus::Approved) {
            if ($variant->product->slug !== $this->slug) {
                abort(redirect()->to(route('product.show', [
                    'slug' => $variant->product->slug,
                    'upid' => $variant->upid,
                ]), 301));
            }
        }

        if (! $this->product || ! $this->currentVariant) {
            abort(404, 'Product or variant not found');
        }

        // Visitor insights, when the visitor allowed it (docs/prompts/visitor-insights.md)
        app(VisitorTracker::class)->record('product_view', 'product', $this->product->id, array_filter([
            'variant_id' => $this->currentVariant->id,
            'vertical_id' => $this->product->vertical_id,
        ]));

        // Already in the cart: start from the details given then
        foreach (app(PersonalisationService::class)->answers($this->savedPersonalisation) as $field) {
            if ($field['type'] !== 'photo') {
                $this->personalisationValues[$field['key']] = $field['value'];
            }
        }
    }

    /**
     * The details this product is made with (names, a date, a photo), or [] for a ready-made product.
     *
     * @return list<array{key: string, label: string, type: string, required?: bool, max?: int, help?: string}>
     */
    #[Computed]
    public function personalisationFields(): array
    {
        return app(PersonalisationService::class)->fieldsFor($this->product);
    }

    /**
     * The details on this product's cart line, when it is in the cart.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function savedPersonalisation(): ?array
    {
        $listing = $this->bestListing;

        return $listing && $this->personalisationFields !== []
            ? app(CartService::class)->personalisationFor($listing->id)
            : null;
    }

    /**
     * Check and store the customer's details; null with errors shown when something is missing.
     *
     * @return array{fields: list<array{key: string, label: string, type: string, value: string}>}|null
     */
    protected function capturePersonalisation(): ?array
    {
        if ($this->personalisationFields === []) {
            return null;
        }

        $photoKey = collect($this->personalisationFields)->firstWhere('type', 'photo')['key'] ?? null;

        try {
            $details = app(PersonalisationService::class)->capture(
                $this->product,
                $this->personalisationValues,
                $photoKey ? [$photoKey => $this->personalisationPhoto] : [],
                $this->savedPersonalisation,
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());
            session()->flash('cart_error', 'Please fill in your personalisation details.');

            return null;
        }

        $this->resetErrorBag();

        return $details;
    }

    #[Computed]
    public function product(): ?Product
    {
        return Product::where('slug', $this->slug)
            ->where('qc_status', ProductQcStatus::Approved)
            ->with([
                'brand',
                'vertical.attributes',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                'variants' => fn ($q) => $q->where('qc_status', VariantQcStatus::Approved)->with([
                    'images' => fn ($img) => $img->where('status', ProductImageStatus::Live),
                    'listings' => fn ($q) => $q->where('status', ListingStatus::Active)->declarationsMet()->whereHas('sellerProfile', fn ($s) => $s->where('status', SellerStatus::Approved)),
                ]),
                'buyBoxListing.sellerProfile',
            ])
            ->first();
    }

    #[Computed]
    public function currentVariant(): ?ProductVariant
    {
        return ProductVariant::where('upid', $this->upid)
            ->where('product_id', $this->product?->id)
            ->where('qc_status', VariantQcStatus::Approved)
            ->with([
                'images' => fn ($img) => $img->where('status', ProductImageStatus::Live),
                'listings' => fn ($q) => $q->where('status', ListingStatus::Active)->declarationsMet()->whereHas('sellerProfile', fn ($s) => $s->where('status', SellerStatus::Approved)),
            ])
            ->first();
    }

    #[Computed]
    public function bestListing(): ?Listing
    {
        if (! $this->currentVariant) {
            return null;
        }

        return app(ProductBuyBoxService::class)->resolveForVariant($this->currentVariant);
    }

    /**
     * The declarations of the listing on the page, so they change with the variant and seller.
     *
     * @return list<array{label: string, value: string}>
     */
    #[Computed]
    public function declarationRows(): array
    {
        return app(DeclarationService::class)->productInfo($this->product, $this->bestListing);
    }

    /**
     * What delivering one of these costs, shown under the price (docs/prompts/delivery-charges.md); null while delivery
     * charges are switched off.
     */
    #[Computed]
    public function deliveryNote(): ?string
    {
        $listing = $this->bestListing;
        // Settlement pricing: shipping is in the price, so delivery is free (docs/prompts/settlement-pricing.md)
        if ($listing && config('pricing.live')) {
            return 'Free delivery';
        }
        $calculator = app(\App\Delivery\DeliveryChargeCalculator::class);
        if (! $listing || ! $calculator->enabled()) {
            return null;
        }

        $line = $calculator->lineFor($listing, 1, (int) $listing->selling_price);
        $charge = $calculator->forPackage($line->packageKey, [$line]);
        if ($charge->chargePaise === 0) {
            return 'Free delivery';
        }

        $price = '₹'.number_format($charge->chargePaise / 100);
        if ($line->heavy) {
            return "Heavy item: delivery {$price}";
        }
        $threshold = $calculator->settings()->free_above_paise;

        return $charge->addForFreePaise !== null && $threshold !== null
            ? "Delivery {$price} · free on ₹".number_format($threshold / 100).'+ from this seller'
            : "Delivery {$price}";
    }

    #[Computed]
    public function countryOfOrigin(): ?string
    {
        return collect($this->declarationRows)->firstWhere('label', 'Country of origin')['value'] ?? null;
    }

    #[Computed]
    public function isInCart(): bool
    {
        if (! $this->bestListing) {
            return false;
        }

        return app(CartService::class)->hasListing($this->bestListing->id);
    }

    #[Computed]
    public function isOwnListing(): bool
    {
        $user = auth()->user();
        if (! $user || ! $user->sellerProfile || ! $this->bestListing) {
            return false;
        }

        return $this->bestListing->seller_profile_id === $user->sellerProfile->id;
    }

    /**
     * Build multi-attribute selector matrix.
     * Unavailable combinations are marked disabled.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function attributeMatrix(): array
    {
        if (! $this->product || ! $this->currentVariant) {
            return [];
        }

        $allVariants = $this->product->variants;
        $currentAttrs = $this->currentVariant->variant_attributes ?? [];

        // Collect all attribute codes across approved variants
        $attrCodes = [];
        foreach ($allVariants as $variant) {
            foreach ($variant->variant_attributes ?? [] as $code => $val) {
                $attrCodes[$code] = true;
            }
        }

        $matrix = [];
        $definitions = $this->product->vertical?->attributes?->keyBy('code') ?? collect();

        foreach (array_keys($attrCodes) as $code) {
            $options = [];
            $definition = $definitions->get($code);

            // The admin's label for each stored value ("navy-blue" -> "Navy Blue"), then the label saved on the
            // variant when it was made, so retired options still read properly
            $labels = [];
            $adminOrder = [];
            foreach (($definition->options ?? []) as $i => $opt) {
                if (isset($opt['value'])) {
                    $labels[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
                    $adminOrder[(string) $opt['value']] = $i;
                }
            }
            foreach ($allVariants as $variant) {
                $snapshotLabel = $variant->attribute_snapshot[$code]['label'] ?? null;
                $value = $variant->variant_attributes[$code] ?? null;
                if ($value !== null && filled($snapshotLabel) && ! isset($labels[(string) $value])) {
                    $labels[(string) $value] = (string) $snapshotLabel;
                }
            }

            // Get distinct values for this attribute code
            $distinctVals = [];
            foreach ($allVariants as $variant) {
                $attrs = $variant->variant_attributes ?? [];
                if (isset($attrs[$code]) && ! in_array($attrs[$code], $distinctVals, true)) {
                    $distinctVals[] = $attrs[$code];
                }
            }

            // In the order the admin listed the options (S, M, L rather than the order variants were added)
            usort($distinctVals, fn ($a, $b) => ($adminOrder[(string) $a] ?? PHP_INT_MAX) <=> ($adminOrder[(string) $b] ?? PHP_INT_MAX));

            foreach ($distinctVals as $val) {
                $isSelected = isset($currentAttrs[$code]) && (string) $currentAttrs[$code] === (string) $val;

                // Candidate combo: swap this attribute to $val keeping other current selections
                $candidateCombo = array_merge($currentAttrs, [$code => $val]);

                // Find variant matching the candidate combination
                $matchedVariant = $allVariants->first(function (ProductVariant $variant) use ($candidateCombo) {
                    $vAttrs = $variant->variant_attributes ?? [];
                    foreach ($candidateCombo as $k => $v) {
                        if (! isset($vAttrs[$k]) || (string) $vAttrs[$k] !== (string) $v) {
                            return false;
                        }
                    }

                    return true;
                });

                $options[] = [
                    'value' => (string) $val,
                    'label' => $labels[(string) $val] ?? (string) $val,
                    'is_selected' => $isSelected,
                    'is_available' => $matchedVariant !== null,
                    'target_upid' => $matchedVariant?->upid,
                ];
            }

            $attrName = $definition && filled($definition->name)
                ? $definition->name
                : ucfirst(str_replace(['_', '-'], ' ', $code));

            $matrix[$code] = [
                'name' => $attrName,
                'options' => $options,
            ];
        }

        return $matrix;
    }

    /**
     * Up to three published blog posts that feature this product, newest first.
     *
     * @return \Illuminate\Support\Collection<int, \App\Blog\Models\BlogPost>
     */
    #[Computed]
    public function featuredInPosts(): \Illuminate\Support\Collection
    {
        if (! $this->product) {
            return collect();
        }

        return \App\Blog\Models\BlogPost::visible()
            ->whereHas('products', fn ($q) => $q->where('products.id', $this->product->id))
            ->with('cover')
            ->orderByDesc('published_at')
            ->limit(3)
            ->get();
    }

    #[Computed]
    public function seo(): SeoData
    {
        // Text an admin set in Admin → SEO wins over these (SeoResolver); the layout adds the site name.
        $defaults = $this->product ? app(SeoDefaults::class)->product($this->product) : ['title' => 'Product', 'description' => null];
        $title = $defaults['title'];
        $desc = $defaults['description'];

        $canonical = ($this->product && $this->currentVariant)
            ? route('product.show', ['slug' => $this->product->slug, 'upid' => $this->currentVariant->upid])
            : null;

        $img = $this->currentVariant?->images->first(fn ($i) => $i->status === ProductImageStatus::Live)
            ?? $this->product?->images->first(fn ($i) => $i->is_primary && $i->status === ProductImageStatus::Live)
            ?? $this->product?->images->first(fn ($i) => $i->status === ProductImageStatus::Live);

        $seo = SeoData::make(
            title: $title,
            description: $desc,
            canonical: $canonical,
            robots: 'index, follow, max-image-preview:large',
            ogType: 'product',
            ogImage: $img?->url(1280),
            ogImageAlt: $this->product?->title,
            schema: ($this->product && $this->currentVariant) ? [
                ProductSchema::build(
                    $this->product,
                    $this->currentVariant,
                    $this->bestListing,
                    $this->reviewSummary,
                    $this->schemaReviews(),
                    $canonical,
                ),
                BreadcrumbSchema::build($this->breadcrumbs),
                ...array_filter([$this->galleryVideo ? VideoSchema::build($this->galleryVideo, $this->product) : null]),
            ] : [],
        );

        return $this->product ? app(SeoResolver::class)->apply(SeoSubjectType::Product, $this->product->id, $seo) : $seo;
    }

    /**
     * The breadcrumb nav and its BreadcrumbList both render from this list, so they always match.
     *
     * @return list<array{name: string, url: string}>
     */
    #[Computed]
    public function breadcrumbs(): array
    {
        $crumbs = [['name' => 'Home', 'url' => route('home')]];
        $vertical = $this->product->vertical;

        if ($vertical) {
            // The category path down to the product type: Home Decor › Wall Decor › Wall Hangings
            $category = $vertical->category;
            foreach ($category?->breadcrumbs() ?? [] as $step) {
                if (Category::whereKey($step['id'])->where('is_active', true)->exists()) {
                    $crumbs[] = ['name' => $step['name'], 'url' => route('products.index', ['category' => $step['slug']])];
                }
            }

            $crumbs[] = [
                'name' => $vertical->name,
                'url' => \App\Catalog\Support\CategoryLandings::verticalUrl($vertical->slug),
            ];

            // The brand's products of this type ("Giftkidukan Wall Hangings"); not for unbranded products
            $brand = $this->product->brand;
            if ($brand && $brand->slug !== 'generic' && filled($brand->name)) {
                $crumbs[] = [
                    'name' => $brand->name.' '.$vertical->name,
                    'url' => route('products.index', ['vertical' => $vertical->slug, 'brands' => [$brand->slug]]),
                ];
            }
        }

        $crumbs[] = [
            'name' => $this->product->title,
            'url' => route('product.show', ['slug' => $this->product->slug, 'upid' => $this->currentVariant->upid]),
        ];

        return $crumbs;
    }

    /**
     * The reviews section's first page: newest approved reviews, at most 10.
     *
     * @return \Illuminate\Support\Collection<int, \App\Reviews\Models\ProductReview>
     */
    protected function schemaReviews(): \Illuminate\Support\Collection
    {
        if (! $this->reviewSummary || $this->reviewSummary->rating_count <= 0) {
            return collect();
        }

        return \App\Reviews\Models\ProductReview::query()
            ->where('reviewable_type', 'product')
            ->where('reviewable_id', $this->product->id)
            ->where('status', \App\Reviews\Enums\ReviewStatus::Approved->value)
            ->orderByDesc('created_at')
            ->limit(min(10, (int) config('reviews.per_page', 5)))
            ->get();
    }

    /**
     * The product's approved video, shown after the main photo (docs/prompts/product-videos.md, V2).
     */
    #[Computed]
    public function galleryVideo(): ?ProductVideo
    {
        return $this->product ? app(ProductVideoService::class)->shown($this->product) : null;
    }

    /**
     * Photos for the gallery: the chosen variant's own first, then the product's, primary first.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\ProductImage>
     */
    #[Computed]
    public function galleryImages(): \Illuminate\Support\Collection
    {
        $isLive = fn ($image) => $image->status === ProductImageStatus::Live;

        return $this->currentVariant->images->filter($isLive)
            ->concat($this->product->images->filter($isLive)->sortBy([['is_primary', 'desc'], ['sort_order', 'asc']]))
            ->unique('id')
            ->values();
    }

    #[Computed]
    public function reviewSummary(): ?\App\Reviews\Models\ReviewSummary
    {
        if (! config('reviews.enabled', true) || ! $this->product) {
            return null;
        }

        return app(\App\Reviews\Services\ProductReviewService::class)->getSummary($this->product->id);
    }

    public function addToCart(CartService $cartService): void
    {
        $listing = $this->bestListing;
        if (! $listing) {
            session()->flash('cart_error', 'This item is not available.');
            return;
        }

        if ($this->isOwnListing) {
            session()->flash('cart_error', 'You cannot add your own listings to your cart.');
            return;
        }

        $personalisation = null;
        if ($this->personalisationFields !== []) {
            $personalisation = $this->capturePersonalisation();
            if ($personalisation === null) {
                return;
            }
        }

        $res = $cartService->add($listing->id, 1, $personalisation);
        if ($res['success']) {
            $this->personalisationPhoto = null;
            unset($this->savedPersonalisation);
            $this->dispatch('cart-updated');
            session()->flash('cart_success', 'Added to cart successfully.');
        } else {
            session()->flash('cart_error', $res['message'] ?? 'Could not add to cart.');
        }
    }

    public function buyNow(CheckoutIntentService $checkoutService): void
    {
        $listing = $this->bestListing;
        if (! $listing) {
            session()->flash('cart_error', 'This item is not available.');
            return;
        }

        if ($this->isOwnListing) {
            session()->flash('cart_error', 'You cannot purchase your own listings.');
            return;
        }

        $personalisation = null;
        if ($this->personalisationFields !== []) {
            $personalisation = $this->capturePersonalisation();
            if ($personalisation === null) {
                return;
            }
        }

        if (! auth()->check()) {
            session([
                'pending_buy_now_listing_id' => $listing->id,
                // Kept through sign-in, so the details reach the order
                'pending_buy_now_personalisation' => $personalisation,
                'url.intended' => route('checkout.resume-buy-now'),
            ]);

            $this->redirect(route('login'));
            return;
        }

        try {
            $intent = $checkoutService->createOrReuseBuyNowIntent(auth()->user(), $listing->id, 1, $personalisation);
            $this->redirect(route('checkout.show', ['intent' => $intent->id]));
        } catch (\DomainException $e) {
            session()->flash('cart_error', $e->getMessage());
        }
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <!-- Breadcrumb -->
    <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-zinc-500 dark:text-zinc-400">
        @foreach ($this->breadcrumbs as $crumb)
            @if ($loop->last)
                <span class="truncate font-medium text-zinc-800 dark:text-zinc-200">{{ $crumb['name'] }}</span>
            @else
                <a href="{{ $crumb['url'] }}" class="hover:text-zinc-800 dark:hover:text-zinc-200" wire:navigate>{{ $crumb['name'] }}</a>
                <span>/</span>
            @endif
        @endforeach
    </nav>

    <!-- Flash Alerts -->
    @if (session()->has('cart_error'))
        <div class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300">
            {{ session('cart_error') }}
        </div>
    @endif
    @if (session()->has('cart_success'))
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/50 dark:text-emerald-300">
            {{ session('cart_success') }}
        </div>
    @endif

    <div class="grid grid-cols-1 gap-10 md:grid-cols-2">
        <!-- Image Section -->
        <x-product-gallery :images="$this->galleryImages" :title="$this->product->title" :video="$this->galleryVideo" />

        <!-- Details Section -->
        <div class="space-y-6">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider text-amber-600 dark:text-amber-400 mb-1">
                    {{ $this->product->brand?->name ?? 'Brand' }}
                </p>
                <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white sm:text-3xl">
                    {{ $this->product->title }}
                </h1>
                @if ($this->product->isPersonalised())
                    <a href="#personalise-heading" class="mt-1.5 inline-block"><x-personalise-badge variant="inline" /></a>
                @endif
                <p class="mt-1.5 text-xs text-zinc-500 dark:text-zinc-400" data-test="bulk-link">
                    Ordering 10 or more for a company or an event? <a href="{{ route('bulk-orders') }}" wire:navigate class="font-semibold text-amber-700 hover:underline dark:text-amber-400">Ask us for a bulk price</a>
                </p>
                @if ($this->currentVariant && count($this->currentVariant->variant_attributes ?? []) > 0)
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        {{ $this->currentVariant->displayTitle() }}
                    </p>
                @endif
                <div class="mt-2">
                    <x-product-rating-pill :summary="$this->reviewSummary" />
                </div>
                {{-- Save and share (docs/prompts/wishlist-share.md) --}}
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <x-wishlist.heart :product-id="$this->product->id" variant="page" />
                    <x-product-share :url="route('product.show', ['slug' => $this->product->slug, 'upid' => $this->currentVariant->upid])" :title="$this->product->title" />
                </div>
            </div>

            <!-- Pricing Box -->
            @php
                $listing = $this->bestListing;
                $inStock = $listing && (int) $listing->stock > 0;
                $sellingPrice = $listing ? $listing->selling_price : $this->product->min_price;
                $mrp = $listing ? $listing->mrp : $this->product->buy_box_mrp;
                $discountPercent = $mrp && $mrp > $sellingPrice ? (int) round((($mrp - $sellingPrice) / $mrp) * 100) : 0;
            @endphp

            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                <div class="flex items-baseline gap-3">
                    <span class="text-3xl font-extrabold text-zinc-900 dark:text-white">
                        ₹{{ number_format((int) $sellingPrice / 100) }}
                    </span>
                    @if ($mrp && $mrp > $sellingPrice)
                        <span class="text-base text-zinc-400 line-through">
                            ₹{{ number_format((int) $mrp / 100) }}
                        </span>
                        <span class="inline-flex items-center rounded-md bg-emerald-600 px-2 py-0.5 text-xs font-semibold text-white">
                            {{ $discountPercent }}% OFF
                        </span>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    @if ($inStock)
                        <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-600 dark:text-emerald-400">
                            <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                            In Stock
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-red-600 dark:text-red-400">
                            <span class="h-2 w-2 rounded-full bg-red-500"></span>
                            Out of stock
                        </span>
                    @endif

                    @if ($listing?->sellerProfile)
                        <span class="text-xs text-zinc-500">&middot;</span>
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">
                            Sold by <a href="{{ route('sellers.show', ['slug' => $listing->sellerProfile->store_slug]) }}" class="font-bold text-zinc-800 hover:underline dark:text-zinc-200">{{ $listing->sellerProfile->store_name }}</a>
                        </span>
                    @endif
                    <x-makers.handmade-badge :listing="$listing" />

                    @if ($inStock && $this->deliveryNote)
                        <span class="text-xs text-zinc-500">&middot;</span>
                        <span class="text-xs font-medium text-zinc-700 dark:text-zinc-300" data-test="product-delivery-note">{{ $this->deliveryNote }}</span>
                    @endif

                    @if ($this->countryOfOrigin)
                        <span class="text-xs text-zinc-500">&middot;</span>
                        <span class="text-xs text-zinc-500 dark:text-zinc-400" data-test="country-of-origin">
                            Country of origin: <span class="font-bold text-zinc-800 dark:text-zinc-200">{{ $this->countryOfOrigin }}</span>
                        </span>
                    @endif
                </div>

                {{-- Made to order: the customer's names, date or photo, sent to the seller with the order --}}
                @if ($this->personalisationFields !== [] && $listing && $inStock && ! $this->isOwnListing)
                    @php($savedPhoto = collect($this->savedPersonalisation['fields'] ?? [])->firstWhere('type', 'photo'))
                    <section class="space-y-4 rounded-xl border border-amber-200 bg-amber-50/60 p-4 dark:border-amber-900/50 dark:bg-amber-950/20" aria-labelledby="personalise-heading" data-test="personalisation-form">
                        <div>
                            <h2 id="personalise-heading" class="text-sm font-bold text-zinc-900 dark:text-white">Personalise it</h2>
                            <p class="text-xs text-zinc-600 dark:text-zinc-400">Made to order with your details. The seller makes it exactly as you write it, so check the spelling. <a href="{{ route('personalised-lamps') }}" class="font-semibold text-amber-700 hover:underline dark:text-amber-400">How it works</a></p>
                        </div>

                        @foreach ($this->personalisationFields as $field)
                            @php($inputId = 'personalise-'.$field['key'])
                            <div wire:key="personalise-{{ $field['key'] }}">
                                <label for="{{ $inputId }}" class="block text-xs font-semibold text-zinc-800 dark:text-zinc-200">
                                    {{ $field['label'] }}@if ($field['required'] ?? false) <span class="text-red-600">*</span>@else <span class="font-normal text-zinc-500">(optional)</span>@endif
                                </label>

                                @if ($field['type'] === 'photo')
                                    <input id="{{ $inputId }}" type="file" wire:model="personalisationPhoto" accept="image/jpeg,image/png,image/webp"
                                           class="mt-1 block w-full text-xs text-zinc-700 file:mr-3 file:rounded-lg file:border-0 file:bg-white file:px-3 file:py-2 file:text-xs file:font-semibold file:text-zinc-800 dark:text-zinc-300 dark:file:bg-zinc-800 dark:file:text-zinc-200" />
                                    <div wire:loading wire:target="personalisationPhoto" class="mt-1 text-xs text-amber-700">Uploading photo…</div>
                                    @if ($personalisationPhoto && ! $errors->has('personalisationPhoto'))
                                        <p class="mt-1 text-xs text-emerald-700 dark:text-emerald-400">Photo ready: {{ $personalisationPhoto->getClientOriginalName() }}</p>
                                    @elseif ($savedPhoto)
                                        <p class="mt-1 text-xs text-emerald-700 dark:text-emerald-400">Your photo is saved. Choose another to replace it.</p>
                                    @endif
                                    <p class="mt-1 text-[11px] text-zinc-500">A clear, well-lit JPG, PNG or WebP, up to 8 MB.</p>
                                @elseif ($field['type'] === 'date')
                                    <input id="{{ $inputId }}" type="date" wire:model="personalisationValues.{{ $field['key'] }}"
                                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
                                @else
                                    <input id="{{ $inputId }}" type="text" wire:model="personalisationValues.{{ $field['key'] }}"
                                           maxlength="{{ min((int) ($field['max'] ?? 120), 120) }}" placeholder="{{ $field['placeholder'] ?? '' }}"
                                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
                                @endif

                                @if (filled($field['help'] ?? null))
                                    <p class="mt-1 text-[11px] text-zinc-500 dark:text-zinc-400">{{ $field['help'] }}</p>
                                @endif
                                @error('personalisation.'.$field['key']) <p class="mt-1 text-xs font-medium text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        @endforeach

                        <p class="border-t border-amber-200 pt-3 text-[11px] text-zinc-600 dark:border-amber-900/50 dark:text-zinc-400" data-test="personalisation-safety-note">
                            Write only what goes on the product. Never enter your phone number, email, address, ID, bank or card details here: Khilauna sends the seller your delivery details, and sellers never need the rest.
                        </p>
                    </section>
                @endif

                {{-- Call to Action Buttons --}}
                <div class="pt-2 flex flex-col sm:flex-row gap-3">
                    @if ($this->isOwnListing)
                        <div class="w-full rounded-xl border border-amber-300 bg-amber-50 p-3 text-center text-xs font-medium text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/40 dark:text-amber-200">
                            You are the seller of this listing. Purchasing your own items is disabled.
                        </div>
                    @elseif (! $listing || ! $inStock)
                        <button type="button" disabled class="flex-1 rounded-xl bg-zinc-200 px-6 py-3.5 text-sm font-bold text-zinc-400 cursor-not-allowed dark:bg-zinc-800 dark:text-zinc-500 text-center">
                            {{ ! $listing ? 'Currently unavailable' : 'Out of stock' }}
                        </button>
                    @else
                        <!-- Add to Cart / Go to Cart Button -->
                        @if ($this->isInCart && $this->personalisationFields !== [])
                            <button
                                type="button"
                                wire:click="addToCart"
                                wire:loading.attr="disabled"
                                class="flex-1 rounded-xl bg-amber-500 px-6 py-3.5 text-center text-sm font-bold text-zinc-900 shadow-sm hover:bg-amber-400 active:scale-[0.99] transition flex items-center justify-center gap-2"
                            >
                                UPDATE DETAILS IN CART
                            </button>
                        @elseif ($this->isInCart)
                            <a
                                href="{{ route('cart') }}"
                                class="flex-1 rounded-xl bg-amber-500 px-6 py-3.5 text-center text-sm font-bold text-zinc-900 shadow-sm hover:bg-amber-400 transition flex items-center justify-center gap-2"
                                wire:navigate
                            >
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3" />
                                </svg>
                                GO TO CART
                            </a>
                        @else
                            <button
                                type="button"
                                wire:click="addToCart"
                                wire:loading.attr="disabled"
                                class="flex-1 rounded-xl bg-amber-500 px-6 py-3.5 text-center text-sm font-bold text-zinc-900 shadow-sm hover:bg-amber-400 active:scale-[0.99] transition flex items-center justify-center gap-2"
                            >
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 3h1.386c.51 0 .955.343 1.087.835l.383 1.437M7.5 14.25a3 3 0 00-3 3h15.75m-12.75-3h11.218c1.121-2.3 2.1-4.684 2.924-7.138a60.114 60.114 0 00-16.536-1.84M7.5 14.25L5.106 5.272M6 20.25a.75.75 0 11-1.5 0 .75.75 0 011.5 0zm12.75 0a.75.75 0 11-1.5 0 .75.75 0 011.5 0z" />
                                </svg>
                                ADD TO CART
                            </button>
                        @endif

                        <!-- Buy Now Button -->
                        <button
                            type="button"
                            wire:click="buyNow"
                            wire:loading.attr="disabled"
                            class="flex-1 rounded-xl bg-orange-600 px-6 py-3.5 text-center text-sm font-bold text-white shadow-sm hover:bg-orange-700 active:scale-[0.99] transition flex items-center justify-center gap-2"
                        >
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" />
                            </svg>
                            BUY NOW
                        </button>
                    @endif
                </div>
            </div>

            <!-- Multi-Attribute Variant Selector -->
            @if (! empty($this->attributeMatrix))
                <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                    @foreach ($this->attributeMatrix as $code => $group)
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400 mb-2">
                                {{ $group['name'] }}
                            </h3>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($group['options'] as $opt)
                                    @if ($opt['is_available'])
                                        <a
                                            href="{{ route('product.show', ['slug' => $this->product->slug, 'upid' => $opt['target_upid']]) }}"
                                            class="rounded-lg border px-3.5 py-2 text-xs font-semibold transition {{ $opt['is_selected'] ? 'border-amber-500 bg-amber-50 text-amber-900 ring-2 ring-amber-500/30 dark:bg-amber-950 dark:text-amber-200' : 'border-zinc-200 bg-white text-zinc-800 hover:border-zinc-300 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200' }}"
                                            wire:navigate
                                        >
                                            {{ $opt['label'] }}
                                        </a>
                                    @else
                                        <button
                                            type="button"
                                            disabled
                                            title="Unavailable in this combination"
                                            class="rounded-lg border border-dashed border-zinc-300 bg-zinc-100 px-3.5 py-2 text-xs font-medium text-zinc-400 line-through cursor-not-allowed opacity-50 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-600"
                                        >
                                            {{ $opt['label'] }}
                                        </button>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            <!-- Highlights -->
            @if (! empty($this->product->highlights))
                <div>
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400 mb-2">Highlights</h3>
                    <ul class="list-disc pl-5 text-sm text-zinc-700 dark:text-zinc-300 space-y-1">
                        @foreach ($this->product->highlights as $highlight)
                            <li>{{ $highlight }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <!-- Description -->
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400 mb-2">Description</h3>
                {{-- Paragraph breaks in the description show as breaks (text only, still escaped) --}}
                <p class="whitespace-pre-line text-sm leading-relaxed text-zinc-600 dark:text-zinc-400" data-test="product-description">{{ trim((string) $this->product->description) }}</p>
            </div>

            <x-product-declarations :rows="$this->declarationRows" />

            @if ($this->featuredInPosts->isNotEmpty())
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-800" data-test="featured-in-blog">
                    <h3 class="mb-3 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">Featured in our blog</h3>
                    <ul class="space-y-3">
                        @foreach ($this->featuredInPosts as $blogPost)
                            <li wire:key="featured-{{ $blogPost->id }}">
                                <a href="{{ $blogPost->url() }}" wire:navigate class="group flex items-center gap-3">
                                    @if ($blogPost->cover)
                                        <img src="{{ $blogPost->cover->url() }}" alt="" loading="lazy" class="h-12 w-20 shrink-0 rounded-md object-cover" />
                                    @endif
                                    <span class="text-sm font-semibold text-zinc-800 group-hover:underline dark:text-zinc-200">{{ $blogPost->title }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>

    <!-- Reviews Section -->
    <livewire:product-reviews-section :product-id="$this->product->id" />

    <div class="mt-12">
        <livewire:recommendations spot="product" :product-ids="[$this->product->id]" lazy :key="'rec-'.$this->product->id" />
    </div>
</div>

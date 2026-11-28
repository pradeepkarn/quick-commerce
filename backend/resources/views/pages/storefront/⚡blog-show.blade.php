<?php

use App\Blog\Models\BlogPost;
use App\Blog\Services\BlogPostService;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Product;
use App\Reviews\Services\ReviewSummaryService;
use App\SEO\Schema\BlogPostingSchema;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\SeoData;
use App\SEO\Services\SeoResolver;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.storefront')] class extends Component {
    public string $slug = '';

    public function mount(string $slug): void
    {
        $this->slug = $slug;

        if (! $this->post) {
            abort(404);
        }
    }

    #[Computed]
    public function post(): ?BlogPost
    {
        return BlogPost::visible()->with(['cover', 'tags'])->where('slug', $this->slug)->first();
    }

    #[Computed]
    public function bodyHtml(): string
    {
        return app(BlogPostService::class)->renderBody($this->post->body);
    }

    /**
     * The products the post names that are on sale now, in the order they appear, for "Shop this post".
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function shopProducts(): Collection
    {
        return $this->post->products()
            ->where('products.qc_status', ProductQcStatus::Approved)
            ->whereNotNull('products.buy_box_listing_id')
            ->with([
                'brand',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                'buyBoxListing.sellerProfile',
                'buyBoxListing.variant',
            ])
            ->get();
    }

    /**
     * Up to three other posts: ones sharing a tag first, then the newest.
     *
     * @return Collection<int, BlogPost>
     */
    #[Computed]
    public function related(): Collection
    {
        $post = $this->post;
        $tagIds = $post->tags->pluck('id');

        $sharing = $tagIds->isEmpty() ? collect() : BlogPost::visible()->with(['cover', 'tags'])
            ->whereKeyNot($post->id)
            ->whereHas('tags', fn ($q) => $q->whereIn('blog_tags.id', $tagIds))
            ->orderByDesc('published_at')
            ->limit(3)
            ->get();

        if ($sharing->count() >= 3) {
            return $sharing;
        }

        $newest = BlogPost::visible()->with(['cover', 'tags'])
            ->whereKeyNot($post->id)
            ->whereNotIn('id', $sharing->pluck('id'))
            ->orderByDesc('published_at')
            ->limit(3 - $sharing->count())
            ->get();

        return $sharing->concat($newest)->values();
    }

    public function seo(): SeoData
    {
        $post = $this->post;
        $image = $post->cover ? url($post->cover->url()) : null;

        return SeoData::make(
            title: $post->seo_title ?: $post->title,
            description: $post->seo_description ?: $post->summary(160),
            canonical: $post->url(),
            robots: $post->noindex ? SeoResolver::NOINDEX_ROBOTS : null,
            ogType: 'article',
            ogImage: $image,
            ogImageAlt: $post->cover?->alt_text,
            schema: [
                BlogPostingSchema::build($post, $image),
                BreadcrumbSchema::build([
                    ['name' => 'Home', 'url' => route('home')],
                    ['name' => 'Blog', 'url' => route('blog.index')],
                    ['name' => $post->title, 'url' => $post->url()],
                ]),
            ],
        );
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    @php $post = $this->post; @endphp

    <article class="mx-auto max-w-3xl" data-test="blog-post">
        <nav class="mb-4 text-xs text-zinc-500 dark:text-zinc-400" aria-label="Breadcrumb">
            <a href="{{ route('home') }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Home</a>
            <span>/</span>
            <a href="{{ route('blog.index') }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Blog</a>
        </nav>

        <header class="space-y-3">
            @if ($post->tags->isNotEmpty())
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($post->tags as $tag)
                        <a href="{{ $tag->url() }}" wire:navigate class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800 hover:bg-amber-100 dark:bg-amber-950/50 dark:text-amber-300">{{ $tag->name }}</a>
                    @endforeach
                </div>
            @endif
            <h1 class="text-3xl font-black leading-tight tracking-tight text-zinc-900 sm:text-4xl dark:text-white">{{ $post->title }}</h1>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                {{ brand_name() }} Team &middot;
                <time datetime="{{ $post->published_at->toIso8601String() }}">{{ $post->published_at->timezone(config('app.timezone'))->format('j F Y') }}</time>
                &middot; {{ $post->readingMinutes() }} min read
            </p>
        </header>

        @if ($post->cover)
            <img src="{{ $post->cover->url() }}" alt="{{ $post->cover->alt_text }}" width="{{ $post->cover->width ?: 1200 }}" height="{{ $post->cover->height ?: 630 }}"
                 fetchpriority="high" class="mt-6 aspect-[1200/630] w-full rounded-2xl object-cover" />
        @endif

        <div class="blog-body mt-6">
            {!! $this->bodyHtml !!}
        </div>

        @if ($post->tags->isNotEmpty())
            <div class="mt-10 flex flex-wrap items-center gap-2 border-t border-zinc-200 pt-6 text-sm dark:border-zinc-800">
                <span class="font-semibold text-zinc-700 dark:text-zinc-300">More on:</span>
                @foreach ($post->tags as $tag)
                    <a href="{{ $tag->url() }}" wire:navigate class="rounded-full border border-zinc-200 px-3 py-1 text-xs font-semibold text-zinc-700 hover:border-amber-400 dark:border-zinc-700 dark:text-zinc-300">{{ $tag->name }}</a>
                @endforeach
            </div>
        @endif
    </article>

    @if ($this->shopProducts->isNotEmpty())
        @php $shopSummaries = app(ReviewSummaryService::class)->getSummariesForProducts($this->shopProducts->pluck('id')->all()); @endphp
        <section class="mx-auto mt-12 max-w-5xl" aria-labelledby="shop-this-post" data-test="shop-this-post">
            <h2 id="shop-this-post" class="mb-5 text-xl font-bold text-zinc-900 dark:text-white">Shop this post</h2>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-5 lg:grid-cols-4">
                @foreach ($this->shopProducts as $product)
                    <x-product-card :product="$product" :summary="$shopSummaries->get($product->id)" heading-tag="h3"
                                    sizes="(min-width: 1024px) 240px, (min-width: 640px) 33vw, 50vw" wire:key="shop-{{ $product->id }}" />
                @endforeach
            </div>
        </section>
    @endif

    @if ($this->related->isNotEmpty())
        <section class="mx-auto mt-14 max-w-5xl" aria-labelledby="more-posts">
            <h2 id="more-posts" class="mb-5 text-xl font-bold text-zinc-900 dark:text-white">More from the blog</h2>
            <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->related as $other)
                    <x-blog.post-card :post="$other" wire:key="related-{{ $other->id }}" />
                @endforeach
            </div>
        </section>
    @endif
</div>

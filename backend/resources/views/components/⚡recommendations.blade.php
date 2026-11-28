<?php

use App\Insights\InterestProfile;
use App\Insights\Recommender;
use App\Insights\VisitorTracker;
use App\Reviews\Services\ReviewSummaryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Recommendation rows (docs/prompts/visitor-insights.md, T3). Loaded after the page (use it with `lazy`).
 * Personal rows only for visitors who allowed personalisation; "popular" and "also viewed" are counts across many
 * visitors and shown to everyone.
 */
new class extends Component {
    #[Locked]
    public string $spot = 'home';

    /** @var list<int> */
    #[Locked]
    public array $productIds = [];

    /**
     * @param  list<int>  $productIds  the product on a product page, or the products in the cart
     */
    public function mount(string $spot = 'home', array $productIds = []): void
    {
        $this->spot = in_array($spot, ['home', 'product', 'cart', 'dashboard'], true) ? $spot : 'home';
        $this->productIds = array_values(array_map('intval', $productIds));
    }

    public function placeholder(): string
    {
        return '<div></div>';
    }

    /**
     * @return list<array{id: string, title: string, subtitle: string|null, products: Collection<int, \App\Models\Product>, viewAll?: string}>
     */
    #[Computed]
    public function rows(): array
    {
        $tracker = app(VisitorTracker::class);
        // Off only when admin switched it off (settings cached before this column existed read as on)
        if ($tracker->settings()->recommendations_enabled === false) {
            return [];
        }

        $recommender = app(Recommender::class);
        $rows = [];

        if ($this->spot === 'dashboard') {
            // The customer's own recently viewed products (when they allowed personalisation), otherwise what is new
            $profile = $tracker->enabled() ? InterestProfile::for($tracker->visitorId(), Auth::guard('web')->id()) : new InterestProfile;
            $recent = $profile->isEmpty() ? new \Illuminate\Database\Eloquent\Collection : $recommender->recentlyViewed($profile);
            $rows[] = $recent->isNotEmpty()
                ? ['id' => 'rec-dash-recent', 'title' => 'Recently viewed', 'subtitle' => 'Products you looked at, newest first.', 'products' => $recent]
                : ['id' => 'rec-dash-new', 'title' => 'New arrivals', 'subtitle' => 'Just added by our sellers.', 'products' => $recommender->buyable()->orderByDesc('id')->limit(Recommender::ROW)->get(), 'viewAll' => route('products.index', ['sort' => 'newest'])];
        } elseif ($this->spot === 'product') {
            $rows[] = ['id' => 'rec-also-viewed', 'title' => 'Customers also viewed', 'subtitle' => null, 'products' => $recommender->alsoViewed($this->productIds)];
        } elseif ($this->spot === 'cart') {
            $rows[] = ['id' => 'rec-cart', 'title' => 'You may also like', 'subtitle' => 'Shoppers who viewed what is in your cart also looked at these.', 'products' => $recommender->alsoViewed($this->productIds)];
        } else {
            $profile = $tracker->enabled() ? InterestProfile::for($tracker->visitorId(), Auth::guard('web')->id()) : new InterestProfile;
            $shown = [];

            if (! $profile->isEmpty()) {
                $recent = $recommender->recentlyViewed($profile);
                $picked = $recommender->pickedForYou($profile, $recent->modelKeys());
                $rows[] = ['id' => 'rec-recent', 'title' => 'Recently viewed', 'subtitle' => null, 'products' => $recent];
                $rows[] = ['id' => 'rec-picked', 'title' => 'Picked for you', 'subtitle' => 'Based on what you have been looking at.', 'products' => $picked];
                $shown = [...$recent->modelKeys(), ...$picked->modelKeys()];
            }
            if (count($shown) < Recommender::ROW) {
                $rows[] = ['id' => 'rec-popular', 'title' => 'Popular right now', 'subtitle' => 'What shoppers are looking at this week.', 'products' => $recommender->popular($shown)];
            }
        }

        return array_values(array_filter($rows, fn (array $row) => $row['products']->isNotEmpty()));
    }

    #[Computed]
    public function summaries(): Collection
    {
        if (! config('reviews.enabled', true)) {
            return collect();
        }
        $ids = collect($this->rows)->flatMap(fn (array $row) => $row['products']->modelKeys())->unique()->values()->all();

        return app(ReviewSummaryService::class)->getSummariesForProducts($ids);
    }
}; ?>

<div @class(['space-y-12 sm:space-y-16', 'hidden' => $this->rows === []]) data-test="recommendations-{{ $spot }}">
    @foreach ($this->rows as $row)
        @if ($spot === 'dashboard')
            {{-- Laid out like the dashboard's own sections --}}
            <section aria-labelledby="{{ $row['id'] }}">
                <div class="mb-3 flex items-end justify-between">
                    <div>
                        <h2 id="{{ $row['id'] }}" class="text-lg font-bold text-zinc-900 dark:text-white">{{ $row['title'] }}</h2>
                        @if ($row['subtitle'])
                            <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ $row['subtitle'] }}</p>
                        @endif
                    </div>
                    @if (! empty($row['viewAll']))
                        <a href="{{ $row['viewAll'] }}" wire:navigate class="shrink-0 text-xs font-semibold text-amber-600 hover:text-amber-700 dark:text-amber-400">View all →</a>
                    @endif
                </div>
                <div class="grid grid-cols-2 gap-3 sm:gap-5 lg:grid-cols-4">
                    @foreach ($row['products'] as $product)
                        <x-product-card :product="$product" :summary="$this->summaries->get($product->id)" heading-tag="h3" sizes="(min-width: 1024px) 240px, 50vw" />
                    @endforeach
                </div>
            </section>
            @continue
        @endif
        <x-home.product-row
            :id="$row['id']"
            :title="$row['title']"
            :subtitle="$row['subtitle']"
            :products="$row['products']"
            :summaries="$this->summaries"
        />
    @endforeach
</div>

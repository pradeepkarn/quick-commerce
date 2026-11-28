<?php

use App\Insights\InsightsReport;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightVisitor;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\Vertical;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One visitor's timeline (docs/prompts/visitor-insights.md, T2): everything they did, newest first.
 */
new #[Layout('layouts.admin')] #[Title('Visitor timeline')] class extends Component {
    use WithPagination;

    public const LABELS = [
        'page_view' => 'Opened a page',
        'product_view' => 'Viewed a product',
        'search' => 'Searched',
        'category_view' => 'Browsed',
        'add_to_cart' => 'Added to cart',
        'remove_from_cart' => 'Removed from cart',
        'add_to_wishlist' => 'Saved to wishlist',
        'checkout_started' => 'Started checkout',
        'order_placed' => 'Placed an order',
    ];

    #[Locked]
    public string $visitorId = '';

    public function mount(string $visitor): void
    {
        abort_unless(InsightVisitor::whereKey($visitor)->exists(), 404);
        $this->visitorId = $visitor;
    }

    #[Computed]
    public function visitor(): InsightVisitor
    {
        return InsightVisitor::with('user:id,name,email,phone')->withCount('events')->findOrFail($this->visitorId);
    }

    /**
     * @return LengthAwarePaginator<int, InsightEvent>
     */
    #[Computed]
    public function events(): LengthAwarePaginator
    {
        return InsightEvent::where('visitor_id', $this->visitorId)->orderByDesc('created_at')->orderByDesc('id')->paginate(100);
    }

    /**
     * Names for the products, listings, categories and types on this page of events.
     *
     * @return array{products: array<int, string>, listings: array<int, string>, categories: array<int, string>, verticals: array<int, string>}
     */
    #[Computed]
    public function names(): array
    {
        $events = collect($this->events->items());
        $ids = fn (string $type) => $events->where('subject_type', $type)->pluck('subject_id')->filter()->unique()->all();
        $productIds = array_merge($ids('product'), $events->map(fn (InsightEvent $e) => (int) ($e->meta['product_id'] ?? 0))->filter()->all());

        return [
            'products' => Product::whereIn('id', array_unique($productIds))->pluck('title', 'id')->all(),
            'listings' => Listing::query()->join('product_variants', 'product_variants.id', '=', 'listings.product_variant_id')
                ->join('products', 'products.id', '=', 'product_variants.product_id')
                ->whereIn('listings.id', $ids('listing'))->pluck('products.title', 'listings.id')->all(),
            'categories' => Category::whereIn('id', $ids('category'))->pluck('name', 'id')->all(),
            'verticals' => Vertical::whereIn('id', $ids('vertical'))->pluck('name', 'id')->all(),
        ];
    }

    public function describe(InsightEvent $event): string
    {
        $names = $this->names;
        $id = (int) $event->subject_id;

        return match ($event->type) {
            'product_view', 'add_to_wishlist' => $names['products'][$id] ?? 'Product #'.$id,
            'search' => '"'.$event->search_query.'" · '.((int) $event->result_count).' found',
            'category_view' => ($event->subject_type === 'vertical' ? $names['verticals'][$id] ?? null : $names['categories'][$id] ?? null) ?? ucfirst((string) $event->subject_type).' #'.$id,
            'add_to_cart', 'remove_from_cart' => ($names['listings'][$id] ?? 'Listing #'.$id).(isset($event->meta['qty']) ? ' × '.$event->meta['qty'] : ''),
            'checkout_started' => ($event->meta['source'] ?? '') === 'buy_now' ? 'Buy Now: '.($names['products'][(int) ($event->meta['product_id'] ?? 0)] ?? 'a product') : 'From the cart',
            'order_placed' => ((int) ($event->meta['items'] ?? 0)).' item(s)',
            default => '',
        };
    }

    public function sourceName(): string
    {
        return $this->visitor->utm_source ?? InsightsReport::sourceName($this->visitor->referrer);
    }
}; ?>

@php
    $visitor = $this->visitor;
    $tz = (string) config('app.display_timezone', 'Asia/Kolkata');
@endphp

<div class="space-y-6">
    <div class="border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <a href="{{ route('admin.insights.dashboard', ['tab' => 'visitors']) }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← Visitors</a>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">
            {{ $visitor->user?->name ?? 'Anonymous visitor' }}
        </h1>
        <p class="font-mono text-xs text-zinc-500 dark:text-zinc-400" data-test="visitor-id">{{ $visitor->id }}</p>
    </div>

    <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6" data-test="visitor-summary">
        @foreach ([
            ['Customer', $visitor->user ? ($visitor->user->email ?? $visitor->user->phone) : 'Not signed in'],
            ['Device', ucfirst((string) ($visitor->device ?? '—'))],
            ['Came from', $this->sourceName()],
            ['First page', $visitor->landing_path ?? '—'],
            ['First seen', $visitor->first_seen_at?->setTimezone($tz)->format('j M Y, g:i a') ?? '—'],
            ['Events', number_format($visitor->events_count)],
        ] as [$label, $value])
            <div class="rounded-xl border border-zinc-200 bg-white p-3 dark:border-zinc-800 dark:bg-zinc-900">
                <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                <dd class="mt-0.5 break-all font-medium text-zinc-900 dark:text-white">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>

    @if ($visitor->consent_choice !== 'all')
        <p class="rounded-xl border border-zinc-200 bg-zinc-50 p-3 text-sm text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400">
            This visitor later chose "Essential only", so nothing new is recorded for them.
        </p>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <table class="min-w-full text-left text-sm" data-test="visitor-timeline">
            <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50">
                <tr><th class="px-4 py-2 font-semibold">When</th><th class="px-4 py-2 font-semibold">What</th><th class="px-4 py-2 font-semibold">Detail</th><th class="px-4 py-2 font-semibold">Page</th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->events as $event)
                    <tr>
                        <td class="whitespace-nowrap px-4 py-2 text-xs text-zinc-500">{{ $event->created_at?->setTimezone($tz)->format('j M, g:i:s a') }}</td>
                        <td class="whitespace-nowrap px-4 py-2 font-medium {{ in_array($event->type, ['add_to_cart', 'checkout_started', 'order_placed'], true) ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-900 dark:text-white' }}">{{ $this::LABELS[$event->type] ?? $event->type }}</td>
                        <td class="px-4 py-2 text-zinc-700 dark:text-zinc-300">{{ $this->describe($event) }}</td>
                        <td class="max-w-xs truncate px-4 py-2 text-xs text-zinc-500" title="{{ $event->path }}">{{ $event->path }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-6 text-center text-sm text-zinc-500">Nothing recorded.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $this->events->links() }}
</div>

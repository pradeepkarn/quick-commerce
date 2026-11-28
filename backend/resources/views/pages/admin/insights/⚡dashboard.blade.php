<?php

use App\Insights\InsightsReport;
use App\Insights\Models\InsightSetting;
use App\Insights\Models\InsightVisitor;
use App\Models\Product;
use App\Models\User;
use App\SEO\Redirects\ProductMatcher;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Insights dashboard (docs/prompts/visitor-insights.md, T2): what visitors who allowed personalisation look
 * at, search for and buy, for a chosen period.
 */
new #[Layout('layouts.admin')] #[Title('Visitor Insights')] class extends Component {
    use WithPagination;

    public const TABS = ['overview' => 'Overview', 'products' => 'Products', 'searches' => 'Searches', 'visitors' => 'Visitors'];

    public const PERIODS = ['today' => 'Today', '7' => '7 days', '30' => '30 days', '90' => '90 days', 'custom' => 'Dates'];

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    #[Url(except: '7')]
    public string $period = '7';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    #[Url(except: '')]
    public string $search = '';

    public function mount(): void
    {
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'overview';
        }
        if (! array_key_exists($this->period, self::PERIODS)) {
            $this->period = '7';
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'period', 'from', 'to', 'search'], true)) {
            $this->resetPage();
            unset($this->report);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function range(): array
    {
        $timezone = (string) config('app.display_timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone);
        $valid = fn (string $date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;

        return match ($this->period) {
            'today' => [$today->format('Y-m-d'), $today->format('Y-m-d')],
            'custom' => [
                $valid($this->from) ? $this->from : $today->subDays(6)->format('Y-m-d'),
                $valid($this->to) ? $this->to : $today->format('Y-m-d'),
            ],
            default => [$today->subDays(max(1, (int) $this->period) - 1)->format('Y-m-d'), $today->format('Y-m-d')],
        };
    }

    #[Computed]
    public function report(): InsightsReport
    {
        [$from, $to] = $this->range();

        // At most a year at a time, so the page stays quick
        $toDate = CarbonImmutable::parse($to);
        if (CarbonImmutable::parse($from)->lessThan($toDate->subDays(365))) {
            $from = $toDate->subDays(365)->format('Y-m-d');
        }

        return new InsightsReport($from, $to);
    }

    #[Computed]
    public function trackingOn(): bool
    {
        return (bool) InsightSetting::current()->tracking_enabled;
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) Auth::guard('admin')->user()?->can(AdminPermissions::INSIGHTS_MANAGE);
    }

    /**
     * Visitors seen in the period, most recent first; search by email, mobile number or visitor ID.
     *
     * @return LengthAwarePaginator<int, InsightVisitor>
     */
    #[Computed]
    public function visitors(): LengthAwarePaginator
    {
        $report = $this->report;
        $term = trim($this->search);

        return InsightVisitor::query()
            ->with('user:id,name,email,phone')
            ->withCount(['events as period_events' => fn (Builder $q) => $q->whereBetween('created_at', [$report->from, $report->to])])
            ->when($term === '', fn (Builder $q) => $q->whereBetween('last_seen_at', [$report->from, $report->to]))
            ->when($term !== '', function (Builder $q) use ($term) {
                if (Str::isUlid(strtoupper($term))) {
                    $q->whereKey(strtoupper($term));

                    return;
                }
                $digits = preg_replace('/\D/', '', $term) ?? '';
                $users = User::query()->where('email', 'like', '%'.$term.'%')
                    ->orWhere('name', 'like', '%'.$term.'%')
                    ->when(strlen($digits) >= 6, fn (Builder $u) => $u->orWhere('phone', 'like', '%'.$digits.'%'))
                    ->limit(50)->pluck('id');
                $q->whereIn('user_id', $users);
            })
            ->orderByDesc('last_seen_at')
            ->paginate(25);
    }

    public function productUrl(?Product $product): ?string
    {
        return $product !== null ? app(ProductMatcher::class)->urlFor($product) : null;
    }
}; ?>

@php
    $report = $this->report;
    $tabClass = fn (bool $on) => 'rounded-lg px-3 py-1.5 '.($on ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800');
    $card = 'rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900';
    $th = 'px-4 py-2 font-semibold';
    $td = 'px-4 py-2';
    $num = fn (int|float $n) => number_format($n);
    $pct = fn (int $part, int $whole) => $whole > 0 ? round($part / $whole * 100, 1).'%' : '–';
    $tz = (string) config('app.display_timezone', 'Asia/Kolkata');
@endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Visitor Insights</h1>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                What shoppers who allowed personalisation look at, search for and buy. Visitors who chose "Essential only" are not counted,
                so treat these as a sample.
            </p>
        </div>
        <div class="flex gap-2">
        <a href="{{ route('admin.insights.segments') }}" wire:navigate data-test="insights-segments-link"
           class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Segments</a>
        <a href="{{ route('admin.insights.settings') }}" wire:navigate data-test="insights-settings-link"
           class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Settings</a>
        </div>
    </div>

    @unless ($this->trackingOn)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="insights-off">
            Tracking is switched off, so nothing new is being recorded.
            @if ($this->canManage) <a href="{{ route('admin.insights.settings') }}" wire:navigate class="font-semibold underline">Switch it on in Settings</a>. @endif
        </div>
    @endunless

    {{-- Filters: one row --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav class="flex flex-wrap gap-1 text-sm font-medium">
            @foreach ($this::TABS as $key => $label)
                <button type="button" wire:click="$set('tab', '{{ $key }}')" class="{{ $tabClass($tab === $key) }}" data-test="insights-tab-{{ $key }}">{{ $label }}</button>
            @endforeach
        </nav>
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <div class="flex gap-1 rounded-lg border border-zinc-200 p-0.5 dark:border-zinc-700">
                @foreach ($this::PERIODS as $key => $label)
                    <button type="button" wire:click="$set('period', '{{ $key }}')" class="rounded-md px-2.5 py-1 {{ $period === (string) $key ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">{{ $label }}</button>
                @endforeach
            </div>
            @if ($period === 'custom')
                <input type="date" wire:model.live="from" class="rounded-lg border border-zinc-300 bg-white px-2 py-1 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" aria-label="From" />
                <input type="date" wire:model.live="to" class="rounded-lg border border-zinc-300 bg-white px-2 py-1 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" aria-label="To" />
            @endif
        </div>
    </div>
    <p class="-mt-3 text-xs text-zinc-500 dark:text-zinc-400">
        {{ $report->from->setTimezone($tz)->format('j M Y') }} – {{ $report->to->setTimezone($tz)->format('j M Y') }} (Indian time)
    </p>

    @if ($tab === 'overview')
        @php
            $totals = $report->totals();
            $shopOrders = $report->shopOrders();
            $daily = $report->daily();
            $audience = $report->audience();
            $funnel = $report->funnel();
            $peak = max(1, max(array_column($daily, 'visitors') ?: [0]));
        @endphp

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6" data-test="insights-totals">
            @foreach ([
                ['Visitors', $totals['visitors']],
                ['Page views', $totals['page_views']],
                ['Product views', $totals['product_views']],
                ['Searches', $totals['searches']],
                ['Added to cart', $totals['add_to_cart']],
            ] as [$label, $value])
                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-bold text-zinc-900 dark:text-white">{{ $num($value) }}</p>
                </div>
            @endforeach
            {{-- Real orders from every customer (not tracking), so it never hides an order from a customer who declined tracking --}}
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900" data-test="insights-shop-orders">
                <p class="text-xs text-zinc-500 dark:text-zinc-400">Orders (all customers)</p>
                <p class="mt-1 text-2xl font-bold text-zinc-900 dark:text-white">{{ $num($shopOrders['placed']) }}</p>
                @if ($shopOrders['cancelled'] > 0)
                    <p class="mt-0.5 text-[11px] text-zinc-500 dark:text-zinc-400">{{ $num($shopOrders['cancelled']) }} cancelled</p>
                @endif
            </div>
        </div>
        <p class="text-[11px] text-zinc-500 dark:text-zinc-400" data-test="insights-consent-note">
            Visitors, views, searches, carts and the boxes below count only visitors who chose "Accept all" in the cookie banner. Orders count every customer.
        </p>

        {{-- Visitors per day: one series, hover a bar for its numbers; the table below has them all --}}
        <div class="{{ $card }}" data-test="insights-daily">
            <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">Visitors per day</h2>
            <div class="mt-4 flex h-40 items-end gap-[2px] border-b border-zinc-200 dark:border-zinc-700">
                @foreach ($daily as $day)
                    <div class="group relative flex h-full flex-1 items-end" tabindex="0" aria-label="{{ $day['date'] }}: {{ $day['visitors'] }} visitors, {{ $day['page_views'] }} page views">
                        <div class="w-full rounded-t-[4px] bg-emerald-600 group-hover:bg-emerald-500 dark:bg-emerald-400 dark:group-hover:bg-emerald-300"
                             style="height: {{ $day['visitors'] > 0 ? max(2, round($day['visitors'] / $peak * 100)) : 0 }}%"></div>
                        <div class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded-md bg-zinc-900 px-2 py-1 text-[11px] text-white shadow group-hover:block group-focus:block dark:bg-white dark:text-zinc-900">
                            {{ \Carbon\CarbonImmutable::parse($day['date'])->format('D j M') }} · {{ $day['visitors'] }} visitors · {{ $day['page_views'] }} page views
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-[11px] text-zinc-500 dark:text-zinc-400">
                <span>{{ \Carbon\CarbonImmutable::parse($daily[0]['date'] ?? 'today')->format('j M') }}</span>
                <span>Peak {{ $num($peak) }}</span>
                <span>{{ \Carbon\CarbonImmutable::parse($daily[count($daily) - 1]['date'] ?? 'today')->format('j M') }}</span>
            </div>
            <details class="mt-3 text-sm">
                <summary class="cursor-pointer text-xs font-medium text-zinc-600 dark:text-zinc-400">Show as a table</summary>
                <table class="mt-2 w-full text-left text-xs">
                    <thead class="text-zinc-500"><tr><th class="py-1">Day</th><th class="py-1 text-right">Visitors</th><th class="py-1 text-right">Page views</th></tr></thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach (array_reverse($daily) as $day)
                            <tr><td class="py-1">{{ \Carbon\CarbonImmutable::parse($day['date'])->format('D j M Y') }}</td><td class="py-1 text-right">{{ $day['visitors'] }}</td><td class="py-1 text-right">{{ $day['page_views'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </details>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            {{-- Path to an order --}}
            <div class="{{ $card }}" data-test="insights-funnel">
                <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">Path to an order</h2>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">Visitors who allowed tracking and did each step in this period.</p>
                <div class="mt-4 space-y-3">
                    @php $first = max(1, $funnel[0]['visitors']); @endphp
                    @foreach ($funnel as $i => $step)
                        <div>
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="text-zinc-700 dark:text-zinc-300">{{ $step['label'] }}</span>
                                <span class="font-semibold text-zinc-900 dark:text-white">{{ $num($step['visitors']) }}
                                    @if ($i > 0)<span class="ml-1 text-xs font-normal text-zinc-500">{{ $pct($step['visitors'], $funnel[$i - 1]['visitors']) }} of the step before</span>@endif
                                </span>
                            </div>
                            <div class="mt-1 h-2 rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div class="h-2 rounded-full bg-emerald-600 dark:bg-emerald-400" style="width: {{ round($step['visitors'] / $first * 100) }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Where they came from --}}
            <div class="{{ $card }}" data-test="insights-sources">
                <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">Where visitors came from</h2>
                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-zinc-500"><tr><th class="py-1">Source</th><th class="py-1 text-right">Visitors</th></tr></thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($audience['sources'] as $source => $count)
                                <tr><td class="py-1 text-zinc-700 dark:text-zinc-300">{{ $source }}</td><td class="py-1 text-right font-medium">{{ $num($count) }}</td></tr>
                            @empty
                                <tr><td colspan="2" class="py-2 text-xs text-zinc-500">No visitors yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-zinc-500"><tr><th class="py-1">Device</th><th class="py-1 text-right">Visitors</th></tr></thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($audience['devices'] as $device => $count)
                                <tr><td class="py-1 capitalize text-zinc-700 dark:text-zinc-300">{{ $device }}</td><td class="py-1 text-right font-medium">{{ $num($count) }}</td></tr>
                            @empty
                                <tr><td colspan="2" class="py-2 text-xs text-zinc-500">No visitors yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($audience['campaigns'] !== [])
                    <h3 class="mt-4 text-xs font-semibold text-zinc-700 dark:text-zinc-300">Campaigns (links with UTM tags)</h3>
                    <table class="mt-1 w-full text-left text-sm">
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($audience['campaigns'] as $c)
                                <tr><td class="py-1 text-zinc-700 dark:text-zinc-300">{{ $c['source'] }}{{ $c['medium'] !== '' ? ' / '.$c['medium'] : '' }}{{ $c['campaign'] !== '' ? ' / '.$c['campaign'] : '' }}</td><td class="py-1 text-right font-medium">{{ $num($c['visitors']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    @endif

    @if ($tab === 'products')
        @php
            $top = $report->topProducts();
            $carted = $report->cartedNotOrdered();
            $categories = $report->topCategories();
        @endphp
        <div class="overflow-x-auto {{ $card }} !p-0" data-test="insights-top-products">
            <h2 class="px-4 pt-4 text-sm font-semibold text-zinc-900 dark:text-white">Most viewed products</h2>
            <table class="mt-2 min-w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50">
                    <tr><th class="{{ $th }}">Product</th><th class="{{ $th }} text-right">Views</th><th class="{{ $th }} text-right">Visitors</th><th class="{{ $th }} text-right">Added to cart</th><th class="{{ $th }} text-right">Orders</th><th class="{{ $th }} text-right">Cart rate</th></tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($top as $row)
                        @php $url = $this->productUrl($row['product']); @endphp
                        <tr>
                            <td class="{{ $td }}">
                                @if ($url)<a href="{{ $url }}" target="_blank" rel="noopener" class="font-medium text-zinc-900 hover:underline dark:text-white">{{ $row['product']?->title }}</a>
                                @else<span class="text-zinc-500">{{ $row['product']?->title ?? 'Removed product #'.$row['product_id'] }}</span>@endif
                            </td>
                            <td class="{{ $td }} text-right font-medium">{{ $num($row['views']) }}</td>
                            <td class="{{ $td }} text-right">{{ $num($row['visitors']) }}</td>
                            <td class="{{ $td }} text-right">{{ $num($row['carts']) }}</td>
                            <td class="{{ $td }} text-right">{{ $num($row['orders']) }}</td>
                            <td class="{{ $td }} text-right">{{ $pct($row['carts'], $row['visitors']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-sm text-zinc-500">No product views in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div class="overflow-x-auto {{ $card }} !p-0" data-test="insights-carted">
                <h2 class="px-4 pt-4 text-sm font-semibold text-zinc-900 dark:text-white">Added to cart, not ordered</h2>
                <p class="px-4 text-xs text-zinc-500 dark:text-zinc-400">Worth a price check, or a reminder offer later.</p>
                <table class="mt-2 min-w-full text-left text-sm">
                    <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50"><tr><th class="{{ $th }}">Product</th><th class="{{ $th }} text-right">Added</th><th class="{{ $th }} text-right">Ordered</th></tr></thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($carted as $row)
                            <tr>
                                <td class="{{ $td }}">{{ $row['product']?->title ?? 'Removed product #'.$row['product_id'] }}</td>
                                <td class="{{ $td }} text-right font-medium">{{ $num($row['carts']) }}</td>
                                <td class="{{ $td }} text-right">{{ $num($row['orders']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-4 py-6 text-center text-sm text-zinc-500">Nothing left in carts in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="overflow-x-auto {{ $card }} !p-0" data-test="insights-categories">
                <h2 class="px-4 pt-4 text-sm font-semibold text-zinc-900 dark:text-white">Most browsed categories</h2>
                <table class="mt-2 min-w-full text-left text-sm">
                    <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50"><tr><th class="{{ $th }}">Category</th><th class="{{ $th }} text-right">Views</th><th class="{{ $th }} text-right">Visitors</th></tr></thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($categories as $row)
                            <tr>
                                <td class="{{ $td }}">{{ $row['name'] }} <span class="text-xs text-zinc-500">{{ $row['kind'] === 'vertical' ? 'type' : 'category' }}</span></td>
                                <td class="{{ $td }} text-right font-medium">{{ $num($row['views']) }}</td>
                                <td class="{{ $td }} text-right">{{ $num($row['visitors']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-4 py-6 text-center text-sm text-zinc-500">No category browsing in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($tab === 'searches')
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ([['Searches with no results', $report->searches(true), 'What people want that the shop does not show: stock it, or add these words to a product title.', 'insights-zero-searches'], ['Top searches', $report->searches(), null, 'insights-top-searches']] as [$heading, $rows, $note, $test])
                <div class="overflow-x-auto {{ $card }} !p-0" data-test="{{ $test }}">
                    <h2 class="px-4 pt-4 text-sm font-semibold text-zinc-900 dark:text-white">{{ $heading }}</h2>
                    @if ($note)<p class="px-4 text-xs text-zinc-500 dark:text-zinc-400">{{ $note }}</p>@endif
                    <table class="mt-2 min-w-full text-left text-sm">
                        <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50"><tr><th class="{{ $th }}">Words</th><th class="{{ $th }} text-right">Searches</th><th class="{{ $th }} text-right">Visitors</th><th class="{{ $th }} text-right">Avg. results</th></tr></thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($rows as $row)
                                <tr>
                                    <td class="{{ $td }}"><a href="{{ route('products.index', ['q' => $row['query']]) }}" target="_blank" rel="noopener" class="hover:underline">{{ $row['query'] }}</a></td>
                                    <td class="{{ $td }} text-right font-medium">{{ $num($row['searches']) }}</td>
                                    <td class="{{ $td }} text-right">{{ $num($row['visitors']) }}</td>
                                    <td class="{{ $td }} text-right">{{ $row['avg_results'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-4 py-6 text-center text-sm text-zinc-500">None in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
    @endif

    @if ($tab === 'visitors')
        <div class="space-y-3">
            <input wire:model.live.debounce.400ms="search" type="search" placeholder="Search by name, email, mobile number or visitor ID…" data-test="insights-visitor-search"
                   class="w-full max-w-md rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                <table class="min-w-full text-left text-sm" data-test="insights-visitors">
                    <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50">
                        <tr><th class="{{ $th }}">Visitor</th><th class="{{ $th }}">Customer</th><th class="{{ $th }}">Device</th><th class="{{ $th }}">Came from</th><th class="{{ $th }}">First seen</th><th class="{{ $th }}">Last seen</th><th class="{{ $th }} text-right">Events</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($this->visitors as $visitor)
                            <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                                <td class="{{ $td }}"><a href="{{ route('admin.insights.visitor', $visitor->id) }}" wire:navigate class="font-mono text-xs text-zinc-900 underline dark:text-white">{{ \Illuminate\Support\Str::substr($visitor->id, -8) }}</a></td>
                                <td class="{{ $td }}">{{ $visitor->user?->name ?? '—' }}</td>
                                <td class="{{ $td }} capitalize">{{ $visitor->device ?? '—' }}</td>
                                <td class="{{ $td }}">{{ $visitor->utm_source ?? \App\Insights\InsightsReport::sourceName($visitor->referrer) }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-xs">{{ $visitor->first_seen_at?->setTimezone($tz)->format('j M, g:i a') }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-xs">{{ $visitor->last_seen_at?->setTimezone($tz)->format('j M, g:i a') }}</td>
                                <td class="{{ $td }} text-right font-medium">{{ $num((int) $visitor->period_events) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-6 text-center text-sm text-zinc-500">{{ $search !== '' ? 'No visitor matches that.' : 'No visitors in this period.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $this->visitors->links() }}
        </div>
    @endif
</div>

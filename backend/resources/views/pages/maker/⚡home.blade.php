<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerPurchaseService;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerSubmission;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The maker's home screen (docs/prompts/artisan-makers.md, A4a; app layout U1): four numbers that matter, what needs
 * them now, and their products. Never shows customers' names, addresses or phone numbers.
 */
new #[Layout('layouts.maker')] class extends Component {
    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    /**
     * @return array{
     *     name: string,
     *     tiles: array{to_make: int, on_sale: int, checking: int, due: int, on_hold: int},
     *     todos: list<array{key: string, text: string, url: string}>,
     *     products: list<array{title: string, live: bool, url: string|null}>
     * }
     */
    public function summary(MakerPurchaseService $purchases): array
    {
        $maker = $this->maker();
        $t = fn (string $key, array $replace = []) => \App\Makers\MakerText::t($key, $replace);
        $name = fn (MakerSubmission $s) => filled($s->title) ? (string) $s->title : $t('untitled');

        $links = MakerListing::with('listing.variant.product')->where('maker_id', $maker->id)->orderBy('id')->get();
        $submissions = MakerSubmission::where('maker_id', $maker->id)->latest('id')->get();
        $byLink = $submissions->whereNotNull('maker_listing_id')->pluck('id', 'maker_listing_id');
        $open = MakerPurchaseOrder::with('lines')->where('maker_id', $maker->id)->whereIn('status', MakerPurchaseOrder::MAKER_OPEN)->oldest('id')->get();

        // Things only the maker can move forward, most urgent first
        $todos = [];
        foreach ($open->where('status', 'raised') as $po) {
            $todos[] = ['key' => 'order', 'text' => $t('todo_order', ['count' => (int) $po->lines->sum('qty')]), 'url' => route('maker.orders.show', $po->id)];
        }
        if (! $maker->hasPickupAddress()) {
            $todos[] = ['key' => 'pickup', 'text' => $t('todo_pickup'), 'url' => route('maker.pickup')];
        }
        foreach ($submissions as $s) {
            $key = match (true) {
                $s->status === MakerSubmission::CHANGES_REQUESTED => 'todo_changes',
                $s->status === MakerSubmission::PRICED => 'todo_priced',
                $s->unlockedLive() => 'todo_unlocked',
                $s->status === MakerSubmission::DRAFT => 'todo_draft',
                default => null,
            };
            if ($key !== null) {
                $todos[] = ['key' => $key, 'text' => $t($key, ['title' => $name($s)]), 'url' => route('maker.products.edit', $s->id)];
            }
        }

        $products = $links->map(fn (MakerListing $link) => [
            'title' => (string) ($link->listing?->variant?->product?->title ?? '—'),
            'live' => $link->approved_at !== null,
            'url' => match (true) {
                $link->approved_at !== null => route('maker.on-sale', $link->id),
                isset($byLink[$link->id]) => route('maker.products.edit', $byLink[$link->id]),
                default => null,
            },
        ])->values()->all();

        return [
            'name' => (string) ($maker->group_name ?: $maker->name),
            'tiles' => [
                'to_make' => (int) $open->sum(fn (MakerPurchaseOrder $po) => $po->lines->sum('qty')),
                'on_sale' => $links->whereNotNull('approved_at')->count(),
                'checking' => $submissions->whereIn('status', [MakerSubmission::SUBMITTED, MakerSubmission::ANSWERED, MakerSubmission::SENT_TO_SELLER])->count(),
                ...(fn (array $b) => ['due' => (int) $b['due'], 'on_hold' => (int) $b['on_hold']])($purchases->balances($maker)),
            ],
            'todos' => $todos,
            'products' => $products,
        ];
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => \App\Makers\MakerText::t($key, $replace);
    $s = $this->summary(app(\App\Makers\MakerPurchaseService::class));
    $rupees = fn (int $paise) => '₹'.number_format($paise / 100, $paise % 100 === 0 ? 0 : 2);
    $tiles = [
        ['key' => 'tile_to_make', 'value' => (string) $s['tiles']['to_make'], 'url' => route('maker.orders'), 'icon' => 'scissors', 'tone' => 'bg-sky-50 text-sky-900 dark:bg-sky-950/50 dark:text-sky-200', 'test' => 'to-make'],
        ['key' => 'tile_on_sale', 'value' => (string) $s['tiles']['on_sale'], 'url' => route('maker.products'), 'icon' => 'check-badge', 'tone' => 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200', 'test' => 'on-sale'],
        ['key' => 'tile_checking', 'value' => (string) $s['tiles']['checking'], 'url' => route('maker.products'), 'icon' => 'clock', 'tone' => 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-200', 'test' => 'checking'],
        ['key' => 'tile_due', 'value' => $rupees($s['tiles']['due']), 'url' => route('maker.money'), 'icon' => 'banknotes', 'tone' => 'bg-violet-50 text-violet-900 dark:bg-violet-950/50 dark:text-violet-200', 'test' => 'due'],
    ];
    $todoIcons = ['order' => 'clipboard-document-list', 'pickup' => 'map-pin', 'todo_changes' => 'pencil-square', 'todo_priced' => 'currency-rupee', 'todo_unlocked' => 'pencil-square', 'todo_draft' => 'document-text'];
    $card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
@endphp

<div class="space-y-5" data-test="maker-home">
    <h1 class="text-2xl font-extrabold leading-tight">{{ $t('hello', ['name' => $s['name']]) }}</h1>

    @if (session('maker_status'))
        <p class="rounded-xl bg-emerald-50 p-3 text-base font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('maker_status') }}</p>
    @endif

    {{-- Four numbers, each one tap from its screen --}}
    <div class="grid grid-cols-2 gap-3" data-test="maker-tiles">
        @foreach ($tiles as $tile)
            <a href="{{ $tile['url'] }}" class="rounded-2xl p-4 {{ $tile['tone'] }}" data-test="maker-tile-{{ $tile['test'] }}">
                <flux:icon :name="$tile['icon']" class="size-6 opacity-80" />
                <p class="mt-2 text-3xl font-extrabold leading-none">{{ $tile['value'] }}</p>
                <p class="mt-1 text-sm font-semibold">{{ $t($tile['key']) }}</p>
                @if ($tile['test'] === 'due' && $s['tiles']['on_hold'] > 0)
                    <p class="mt-0.5 text-xs" data-test="maker-on-hold">{{ $t('tile_on_hold', ['amount' => $rupees($s['tiles']['on_hold'])]) }}</p>
                @endif
            </a>
        @endforeach
    </div>

    {{-- What only they can move forward --}}
    <section class="{{ $card }}" data-test="maker-todos">
        <h2 class="text-lg font-bold">{{ $t('needs_you') }}</h2>
        @if ($s['todos'] === [])
            <p class="mt-2 flex items-center gap-2 text-base text-zinc-600 dark:text-zinc-400" data-test="maker-all-done">
                <flux:icon.check-circle class="size-6 text-emerald-600" /> {{ $t('all_done') }}
            </p>
        @else
            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($s['todos'] as $todo)
                    <li>
                        <a href="{{ $todo['url'] }}" class="flex items-center gap-3 py-3" data-test="maker-todo-{{ $todo['key'] }}">
                            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300">
                                <flux:icon :name="$todoIcons[$todo['key']] ?? 'arrow-right'" class="size-5" />
                            </span>
                            <span class="min-w-0 flex-1 text-base font-semibold">{{ $todo['text'] }}</span>
                            <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- Their products, each opening its screen --}}
    <section class="{{ $card }}">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-lg font-bold">{{ $t('products') }}</h2>
            <a href="{{ route('maker.products') }}" class="text-base font-semibold text-emerald-700 dark:text-emerald-400" data-test="maker-products-link">{{ $t('see_all') }}</a>
        </div>
        @if ($s['products'] === [])
            <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('products_none') }}</p>
        @else
            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach (array_slice($s['products'], 0, 5) as $product)
                    <li>
                        @if ($product['url'])
                            <a href="{{ $product['url'] }}" class="flex items-center gap-3 py-3" data-test="maker-home-product">
                        @else
                            <div class="flex items-center gap-3 py-3">
                        @endif
                            <span class="min-w-0 flex-1">
                                <span class="block break-words text-base font-semibold">{{ $product['title'] }}</span>
                                <span class="mt-1.5 inline-block rounded-full px-2.5 py-1 text-sm font-semibold {{ $product['live'] ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' }}">{{ $product['live'] ? $t('live') : $t('waiting') }}</span>
                            </span>
                            @if ($product['url'])
                                <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
                            @endif
                        @if ($product['url'])
                            </a>
                        @else
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        <a href="{{ route('maker.products.new') }}" class="mt-3 flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700" data-test="maker-add-product-home">
            <flux:icon.plus class="size-6" /> {{ $t('add_product') }}
        </a>
    </section>
</div>

<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerSubmissionService;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerSubmission;
use Livewire\Attributes\Layout;
use App\Makers\MakerText;
use Livewire\Component;

/**
 * The maker's products (docs/prompts/artisan-makers.md, A4b): those on sale, and those they added that are not on
 * sale yet, each with where it stands.
 */
new #[Layout('layouts.maker')] class extends Component {
    /** @return array{onSale: list<array{id: int, title: string, price: int, payout: int, paused: bool, photo: string|null}>, added: list<array{id: int, title: string, status: string, photo: string|null}>} */
    public function lists(MakerSubmissionService $submissions): array
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        $onSale = MakerListing::with('listing.variant.product.images')->where('maker_id', $maker->id)->whereNotNull('approved_at')->orderByDesc('id')->get()
            ->filter(fn (MakerListing $link) => $link->listing !== null)
            ->map(fn (MakerListing $link) => [
                'id' => $link->id,
                'title' => (string) ($link->listing->variant?->product?->title ?? '—'),
                'price' => $link->listing->selling_price,
                'payout' => $submissions->currentPayout($link),
                'paused' => $link->listing->status === \App\Enums\ListingStatus::Inactive,
                'photo' => ($image = $link->listing->variant?->product?->images->sortBy('sort_order')->first()) !== null
                    ? \Illuminate\Support\Facades\Storage::disk('public')->url($image->path) : null,
            ])->values()->all();

        $added = MakerSubmission::where('maker_id', $maker->id)->where('status', '!=', MakerSubmission::APPROVED)->orderByDesc('updated_at')->get()
            ->map(fn (MakerSubmission $s) => [
                'id' => $s->id, 'title' => (string) ($s->title ?: MakerText::t('untitled')), 'status' => $s->status,
                'photo' => $s->photoList() !== [] ? route('maker.photo', [$s->id, 0]) : null,
            ])->all();

        return ['onSale' => $onSale, 'added' => $added];
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $l = $this->lists(app(\App\Makers\MakerSubmissionService::class));
    $card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
    $thumb = fn (?string $url) => $url
        ? '<img src="'.e($url).'" alt="" class="size-16 shrink-0 rounded-xl object-cover" loading="lazy">'
        : '<span class="flex size-16 shrink-0 items-center justify-center rounded-xl bg-zinc-100 text-zinc-400 dark:bg-zinc-800"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg></span>';
    $badge = [
        'draft' => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
        'submitted' => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
        'changes_requested' => 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
        'priced' => 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
        'answered' => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
        'sent_to_seller' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
        'rejected' => 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300',
    ];
@endphp

<div class="space-y-5" data-test="maker-products">
    <a href="{{ route('maker.products.new') }}" class="flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700" data-test="maker-add-product">
        <flux:icon.plus class="size-6" /> {{ $t('add_product') }}
    </a>

    @if ($l['onSale'] !== [])
        <section class="{{ $card }}">
            <h2 class="text-lg font-bold">{{ $t('on_sale_title') }}</h2>
            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($l['onSale'] as $p)
                    <li>
                        <a href="{{ route('maker.on-sale', $p['id']) }}" class="flex items-center gap-3 py-3" data-test="maker-on-sale-{{ $p['id'] }}">
                            {!! $thumb($p['photo']) !!}
                            <span class="min-w-0 flex-1">
                                <span class="block break-words text-base font-semibold">{{ $p['title'] }}</span>
                                <span class="mt-1 block text-sm text-zinc-600 dark:text-zinc-400">{{ $t('you_get_now', ['payout' => ltrim(MakerText::rupees($p['payout']), '₹')]) }}</span>
                                <span class="mt-1.5 inline-block rounded-full px-2.5 py-1 text-sm font-semibold {{ $p['paused'] ? 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' }}">{{ $p['paused'] ? $t('paused') : $t('live') }}</span>
                            </span>
                            <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="{{ $card }}">
        <h2 class="text-lg font-bold">{{ $t('added_by_you') }}</h2>
        @if ($l['added'] === [])
            <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('products_none') }}</p>
        @else
            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($l['added'] as $s)
                    <li>
                        <a href="{{ route('maker.products.edit', $s['id']) }}" class="flex items-center gap-3 py-3" data-test="maker-submission-{{ $s['id'] }}">
                            {!! $thumb($s['photo']) !!}
                            <span class="min-w-0 flex-1">
                                <span class="block break-words text-base font-semibold">{{ $s['title'] }}</span>
                                <span class="mt-1.5 inline-block rounded-full px-2.5 py-1 text-sm font-semibold {{ $badge[$s['status']] ?? '' }}">{{ $t('st_'.$s['status']) }}</span>
                                <span class="mt-1 block text-sm text-zinc-600 dark:text-zinc-400" data-test="maker-next-{{ $s['id'] }}">{{ $t('next_'.$s['status']) }}</span>
                            </span>
                            <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>

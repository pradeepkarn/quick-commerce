<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerText;
use App\Makers\Models\MakerPurchaseOrder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The maker's orders to make (docs/prompts/artisan-makers.md, A4c): open ones first with the date to send by, then
 * earlier ones. Only what to make and what they get; never the customer.
 */
new #[Layout('layouts.maker')] class extends Component {
    /** @return Collection<int, MakerPurchaseOrder> */
    public function purchaseOrders(): Collection
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return MakerPurchaseOrder::with('lines')->where('maker_id', $maker->id)->latest('id')->limit(200)->get();
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    [$open, $past] = $this->purchaseOrders()->partition(fn ($po) => in_array($po->status, MakerPurchaseOrder::MAKER_OPEN, true));
    $card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
@endphp

<div class="space-y-5" data-test="maker-orders">
    <section class="space-y-3">
        <h2 class="px-1 text-lg font-bold">{{ $t('make_now') }}</h2>
        @if ($open->isEmpty())
            <div class="{{ $card }} flex items-center gap-3">
                <flux:icon.check-circle class="size-8 shrink-0 text-emerald-600" />
                <p class="text-base text-zinc-600 dark:text-zinc-400">{{ $t('orders_none') }}</p>
            </div>
        @else
            @foreach ($open->sortBy(fn ($po) => $po->sendBy()) as $po)
                @php
                    $sendBy = $po->sendBy();
                    $late = $sendBy->isPast();
                @endphp
                <a href="{{ route('maker.orders.show', $po->id) }}" class="{{ $card }} block" data-test="maker-po-{{ $po->id }}">
                    <div class="flex items-start gap-3">
                        <span class="flex size-14 shrink-0 flex-col items-center justify-center rounded-xl bg-sky-50 text-sky-900 dark:bg-sky-950/50 dark:text-sky-200">
                            <span class="text-2xl font-extrabold leading-none">{{ (int) $po->lines->sum('qty') }}</span>
                            <span class="text-xs font-semibold">{{ $t('pcs') }}</span>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block break-words text-base font-bold">{{ $po->lines->map(fn ($l) => $l->qty.' × '.$l->title)->implode(', ') }}</span>
                            <span class="mt-1.5 flex flex-wrap gap-1.5">
                                <span class="rounded-full bg-amber-100 px-2.5 py-1 text-sm font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-300">{{ $t('po_'.$po->status) }}</span>
                                <span class="rounded-full px-2.5 py-1 text-sm font-semibold {{ $late ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}">{{ $t('send_by', ['date' => $sendBy->format('d M')]) }}{{ $late ? ' · '.$t('late') : '' }}</span>
                            </span>
                            <span class="mt-1.5 block text-base font-semibold text-emerald-700 dark:text-emerald-400">{{ $t('you_get_total', ['amount' => MakerText::rupees($po->total_paise)]) }}</span>
                        </span>
                        <flux:icon.chevron-right class="mt-4 size-5 shrink-0 text-zinc-400" />
                    </div>
                </a>
            @endforeach
        @endif
    </section>

    @if ($past->isNotEmpty())
        <section class="{{ $card }}">
            <h2 class="text-lg font-bold">{{ $t('past_orders') }}</h2>
            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($past as $po)
                    <li>
                        <a href="{{ route('maker.orders.show', $po->id) }}" class="flex items-center gap-3 py-3">
                            <span class="min-w-0 flex-1">
                                <span class="block break-words text-base">{{ $po->lines->map(fn ($l) => $l->qty.' × '.$l->title)->implode(', ') }}</span>
                                <span class="mt-0.5 block text-sm text-zinc-500">{{ $po->number }} · {{ $po->created_at?->format('d M Y') }}</span>
                                <span class="mt-1.5 inline-block rounded-full px-2.5 py-1 text-sm font-semibold {{ $po->status === 'qc_passed' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : ($po->status === 'qc_failed' ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' : 'bg-zinc-100 dark:bg-zinc-800') }}">{{ $t('po_'.$po->status) }}</span>
                            </span>
                            <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>

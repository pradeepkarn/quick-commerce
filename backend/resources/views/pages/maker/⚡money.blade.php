<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerPurchaseService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerLedgerEntry;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The maker's money (docs/prompts/artisan-makers.md, A4c): on hold (with the date it becomes due), to be paid, paid
 * (with the UTR), and returns taken off, with their purchase vouchers and debit notes. Read only.
 */
new #[Layout('layouts.maker')] class extends Component {
    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    /** @return Collection<int, MakerLedgerEntry> */
    public function entries(): Collection
    {
        return MakerLedgerEntry::with('purchaseOrder')->where('maker_id', $this->maker()->id)->latest('id')->limit(300)->get();
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $money = app(MakerPurchaseService::class)->balances($this->maker());
    $entries = $this->entries();
    $card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
@endphp

<div class="space-y-5" data-test="maker-money">
    {{-- What is coming to them, what is waiting, and what they got --}}
    <div class="rounded-2xl bg-emerald-600 p-4 text-white" data-test="maker-money-due">
        <p class="text-sm font-semibold opacity-90">{{ $t('due') }}</p>
        <p class="text-3xl font-extrabold">{{ MakerText::rupees($money['due']) }}</p>
        <p class="text-sm opacity-90">{{ $t('due_hint') }}</p>
    </div>
    <dl class="grid grid-cols-2 gap-3">
        <div class="rounded-2xl bg-amber-50 p-4 text-amber-900 dark:bg-amber-950/50 dark:text-amber-200" data-test="maker-money-hold">
            <dt class="text-sm font-semibold">{{ $t('on_hold') }}</dt>
            <dd class="text-2xl font-extrabold">{{ MakerText::rupees($money['on_hold']) }}</dd>
            <dd class="text-xs">{{ $t('on_hold_hint') }}</dd>
        </div>
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="maker-money-paid">
            <dt class="text-sm font-semibold text-zinc-600 dark:text-zinc-400">{{ $t('paid') }}</dt>
            <dd class="text-2xl font-extrabold">{{ MakerText::rupees($money['paid']) }}</dd>
        </div>
    </dl>

    <section class="{{ $card }}">
        <h2 class="text-lg font-bold">{{ $t('money_history') }}</h2>
        @if ($entries->isEmpty())
            <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('no_entries') }}</p>
        @else
            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($entries as $entry)
                    @php
                        $holdUntil = $entry->status === MakerLedgerEntry::ON_HOLD ? ($entry->due_at ?? $entry->cap_at) : null;
                    @endphp
                    <li class="flex items-start gap-3 py-3" data-test="maker-entry-{{ $entry->id }}">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-full {{ match ($entry->type) {
                            MakerLedgerEntry::PAYMENT => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
                            MakerLedgerEntry::PURCHASE_RETURN => 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300',
                            default => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
                        } }}">
                            <flux:icon :name="match ($entry->type) { MakerLedgerEntry::PAYMENT => 'banknotes', MakerLedgerEntry::PURCHASE_RETURN => 'arrow-uturn-left', default => 'shopping-bag' }" class="size-5" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-base font-semibold">
                                {{ match ($entry->type) {
                                    MakerLedgerEntry::PURCHASE => $t('e_purchase', ['po' => $entry->purchaseOrder?->number ?? '']),
                                    MakerLedgerEntry::PURCHASE_RETURN => $t('e_purchase_return'),
                                    default => $t('e_payment'),
                                } }}
                            </span>
                            <span class="block text-sm text-zinc-500">
                                {{ ($entry->paid_on ?? $entry->created_at)?->format('d M Y') }}
                                @if ($entry->type === MakerLedgerEntry::PURCHASE)
                                    · {{ $holdUntil ? $t('on_hold_until', ['date' => $holdUntil->format('d M Y')]) : $t('due_now') }}
                                @endif
                                @if ($entry->utr) · {{ $t('utr', ['utr' => $entry->utr]) }} @endif
                            </span>
                            @if ($entry->type === MakerLedgerEntry::PURCHASE && $entry->purchaseOrder?->voucher_number)
                                <a href="{{ route('maker.voucher', $entry->purchase_order_id) }}" target="_blank" class="text-sm font-semibold text-emerald-700 dark:text-emerald-400">{{ $t('download') }}: {{ $entry->purchaseOrder->voucher_number }}</a>
                            @elseif ($entry->type === MakerLedgerEntry::PURCHASE_RETURN && $entry->document_number)
                                <a href="{{ route('maker.debit-note', $entry->id) }}" target="_blank" class="text-sm font-semibold text-emerald-700 dark:text-emerald-400">{{ $t('download') }}: {{ $entry->document_number }}</a>
                            @endif
                        </span>
                        @if ($entry->type === MakerLedgerEntry::PAYMENT)
                            {{-- Money the maker received --}}
                            <span class="shrink-0 text-base font-bold text-emerald-700 dark:text-emerald-400">{{ MakerText::rupees(abs($entry->amount_paise)) }}</span>
                        @else
                            <span class="shrink-0 text-base font-bold {{ $entry->amount_paise < 0 ? 'text-red-700 dark:text-red-400' : '' }}">{{ $entry->amount_paise < 0 ? '−' : '' }}{{ MakerText::rupees(abs($entry->amount_paise)) }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>

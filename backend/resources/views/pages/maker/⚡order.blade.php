<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerPurchaseService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerSetting;
use App\Models\SellerProfile;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One order to make (docs/prompts/artisan-makers.md, A4c): what to make, what they get, where to send it, and the two
 * steps the maker marks themselves: "being made" and "sent" (with the courier and tracking number).
 */
new #[Layout('layouts.maker')] class extends Component {
    #[Locked]
    public int $poId;

    public string $courier = '';

    public string $tracking = '';

    public function mount(int $purchaseOrder): void
    {
        $this->poId = MakerPurchaseOrder::where('maker_id', $this->maker()->id)->findOrFail($purchaseOrder)->id;
    }

    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    public function po(): MakerPurchaseOrder
    {
        return MakerPurchaseOrder::with('lines')->where('maker_id', $this->maker()->id)->findOrFail($this->poId);
    }

    public function markMaking(MakerPurchaseService $purchases): void
    {
        $this->mark($purchases, 'in_production');
    }

    public function markSent(MakerPurchaseService $purchases): void
    {
        $this->mark($purchases, 'dispatched');
    }

    protected function mark(MakerPurchaseService $purchases, string $status): void
    {
        $this->resetErrorBag();
        try {
            $purchases->markByMaker($this->maker(), $this->po(), $status, $this->courier, $this->tracking);
        } catch (\DomainException $e) {
            $this->addError('mark', MakerText::t($e->getMessage()));

            return;
        }
        session()->flash('maker_status', MakerText::t('marked'));
    }

    /**
     * A5c: for a package the maker ships themselves, whether the courier label and the tax invoice are ready to print
     * (the seller or admin books the courier; the invoice is issued then).
     *
     * @return array{label: bool, invoice: bool}
     */
    public function documents(): array
    {
        $po = $this->po();
        if (! $po->ships_direct || $po->seller_order_id === null) {
            return ['label' => false, 'invoice' => false];
        }

        return [
            'label' => app(\App\Orders\Contracts\PackageLabelLookupInterface::class)->hasSavedLabel((string) $po->seller_order_id),
            'invoice' => filled(\App\Orders\Models\SellerOrder::withoutGlobalScopes()->whereKey($po->seller_order_id)->value('invoice_number')),
        ];
    }

    /** Where to send it: the house seller's pickup address (Faridabad), never a customer's. */
    public function sendTo(): string
    {
        $house = SellerProfile::find($this->maker()->sellerProfileId());

        return $house === null ? '' : trim(implode(', ', array_filter([
            $house->legal_name ?? $house->store_name, $house->pickup_address_line1, $house->pickup_address_line2,
            $house->pickup_city, $house->pickup_state, $house->pickup_postal_code,
        ])));
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $po = $this->po();
    $open = in_array($po->status, MakerPurchaseOrder::MAKER_OPEN, true);
    $sendBy = $po->sendBy();
    $card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
    $input = 'mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-base dark:border-zinc-700 dark:bg-zinc-800';
@endphp

<div class="space-y-5" data-test="maker-order">
    @php
        $flow = ['raised', 'in_production', 'dispatched', 'received', 'qc_passed'];
        $at = array_search($po->status, $flow, true);
    @endphp
    <div class="{{ $card }}" data-test="maker-po-progress">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-sm text-zinc-500">{{ $po->number }}</p>
                <p class="text-xl font-extrabold">{{ $t('po_'.$po->status) }}</p>
            </div>
            @if ($open)
                <span class="shrink-0 rounded-full px-2.5 py-1 text-sm font-semibold {{ $sendBy->isPast() ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' }}">{{ $t('send_by', ['date' => $sendBy->format('d M')]) }}</span>
            @endif
        </div>
        @if ($at !== false)
            <ol class="mt-4 grid grid-cols-5 gap-1">
                @foreach (['os_new', 'os_making', 'os_sent', 'os_reached', 'os_bought'] as $i => $key)
                    <li class="text-center">
                        <span class="mx-auto block h-1.5 rounded-full {{ $at >= $i ? 'bg-emerald-600' : 'bg-zinc-200 dark:bg-zinc-700' }}"></span>
                        <span class="mt-1.5 block text-xs font-semibold {{ $at >= $i ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-500' }}">{{ $t($key) }}</span>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>

    @if (session('maker_status'))
        <p class="rounded-xl bg-emerald-50 p-3 text-base font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('maker_status') }}</p>
    @endif
    @error('mark') <p class="rounded-xl bg-red-50 p-3 text-base font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300" data-test="maker-mark-error">{{ $message }}</p> @enderror

    <section class="{{ $card }}">
        <ul class="divide-y divide-zinc-100 dark:divide-zinc-800">
            @foreach ($po->lines as $line)
                <li class="flex items-center justify-between gap-3 py-2.5">
                    <span class="text-base"><span class="font-bold">{{ $line->qty }} ×</span> {{ $line->title }}</span>
                    <span class="shrink-0 text-sm text-zinc-600 dark:text-zinc-400">{{ $t('each', ['amount' => MakerText::rupees($line->unit_payout_paise)]) }}</span>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-xl font-extrabold" data-test="maker-po-total">{{ $t('you_get_total', ['amount' => MakerText::rupees($po->total_paise)]) }}</p>
    </section>

    @if ($po->courier_name)
        <p class="rounded-xl bg-zinc-100 p-3 text-base dark:bg-zinc-800">{{ $t('sent_with', ['courier' => $po->courier_name]) }}{{ $po->tracking_number ? ' · '.$po->tracking_number : '' }}</p>
    @endif
    @if ($po->status === 'qc_failed' && $po->qc_note)
        <div class="rounded-xl border border-red-300 bg-red-50 p-4 dark:border-red-900 dark:bg-red-950/30">
            <p class="text-sm font-bold text-red-800 dark:text-red-300">{{ $t('qc_note_label') }}</p>
            <p class="mt-1 text-base">{{ $po->qc_note }}</p>
        </div>
    @endif

    @if ($open && $po->ships_direct)
        {{-- A5c: they pack it and hand it to the courier; the label and invoice come from the seller's booking --}}
        @php
            $docs = $this->documents();
        @endphp
        <section class="{{ $card }} space-y-3" data-test="maker-ship-direct">
            <p class="text-lg font-bold">{{ $t('direct_title') }}</p>
            <p class="text-base text-zinc-600 dark:text-zinc-400">{{ $t('direct_intro') }}</p>
            @if ($docs['label'] || $docs['invoice'])
                <div class="grid gap-2">
                    @if ($docs['label'])
                        <a href="{{ route('maker.package-label', $po->id) }}" target="_blank" class="block rounded-xl bg-zinc-900 px-4 py-3 text-center text-base font-bold text-white dark:bg-white dark:text-zinc-900" data-test="maker-label">{{ $t('print_label') }}</a>
                    @endif
                    @if ($docs['invoice'])
                        <a href="{{ route('maker.package-invoice', $po->id) }}" target="_blank" class="block rounded-xl border border-zinc-300 px-4 py-3 text-center text-base font-semibold dark:border-zinc-700" data-test="maker-invoice">{{ $t('print_invoice') }}</a>
                    @endif
                </div>
            @else
                <p class="rounded-xl bg-amber-50 p-3 text-base text-amber-900 dark:bg-amber-950/40 dark:text-amber-200" data-test="maker-label-waiting">{{ $t('label_waiting') }}</p>
            @endif
        </section>

        <div class="sticky z-20 -mx-4 grid gap-2 border-t border-zinc-200 bg-zinc-100/95 px-4 py-3 backdrop-blur dark:border-zinc-800 dark:bg-zinc-950/95" style="bottom: calc(4.5rem + env(safe-area-inset-bottom))" data-test="maker-order-actions">
            @if ($po->status === 'raised')
                <button type="button" wire:click="markMaking" class="w-full rounded-xl border border-emerald-600 bg-white px-4 py-3 text-lg font-bold text-emerald-700 dark:bg-zinc-900 dark:text-emerald-400" data-test="maker-mark-making">{{ $t('mark_making') }}</button>
            @endif
            <button type="button" wire:click="markSent" @disabled(! $docs['label']) class="w-full rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white hover:bg-emerald-700 disabled:opacity-40" data-test="maker-handed-over">{{ $t('handed_over') }}</button>
        </div>
    @elseif ($open)
        <section class="{{ $card }} space-y-3">
            <p class="text-sm font-bold text-zinc-600 dark:text-zinc-300">{{ $t('send_to') }}</p>
            <p class="text-base" data-test="maker-send-to">{{ $this->sendTo() }}</p>
        </section>

        @if ($po->status === 'raised')
            <button type="button" wire:click="markMaking" class="w-full rounded-xl border border-emerald-600 px-4 py-3.5 text-lg font-bold text-emerald-700 dark:text-emerald-400" data-test="maker-mark-making">{{ $t('mark_making') }}</button>
        @endif

        <form wire:submit="markSent" class="{{ $card }} space-y-3">
            <div>
                <label for="po-courier" class="block text-base font-semibold">{{ $t('courier') }}</label>
                <input id="po-courier" type="text" wire:model="courier" maxlength="80" class="{{ $input }}" placeholder="{{ $t('courier_hint') }}" />
            </div>
            <div>
                <label for="po-tracking" class="block text-base font-semibold">{{ $t('tracking') }}</label>
                <input id="po-tracking" type="text" wire:model="tracking" maxlength="80" class="{{ $input }}" />
            </div>
            <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700" data-test="maker-mark-sent">{{ $t('mark_sent') }}</button>
        </form>
    @endif

    @if ($po->voucher_number)
        <a href="{{ route('maker.voucher', $po->id) }}" target="_blank" class="block rounded-xl border border-zinc-300 px-4 py-3 text-center text-base font-semibold dark:border-zinc-700">{{ $t('download') }}: {{ $po->voucher_number }}</a>
    @endif
</div>

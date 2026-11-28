<?php

namespace App\Livewire\Maker;

use App\Enums\ListingStatus;
use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerSubmissionService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerPayoutChange;
use App\Makers\Models\MakerSetting;
use App\Makers\PayoutCalculator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A maker's product that is on sale (docs/prompts/artisan-makers.md, A4b): what the customer pays and what they get,
 * and the only things they can still change: their payout, pieces ready to sell, and stop / start selling.
 */
new #[Layout('layouts.maker')] class extends Component {
    #[Locked]
    public int $linkId;

    public string $newPayout = '';

    public string $pieces = '';

    public function mount(int $link): void
    {
        $found = MakerListing::with('listing')->where('maker_id', $this->maker()->id)->whereNotNull('approved_at')->findOrFail($link);
        $this->linkId = $found->id;
        $this->pieces = (string) $found->listing->stock;
    }

    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    public function link(): MakerListing
    {
        return MakerListing::with('listing.variant.product.vertical')->where('maker_id', $this->maker()->id)->whereNotNull('approved_at')->findOrFail($this->linkId);
    }

    public function changePayout(MakerSubmissionService $submissions): void
    {
        $this->resetErrorBag();
        if (! is_numeric($this->newPayout) || (float) $this->newPayout <= 0) {
            $this->addError('payout', MakerText::t('payout_too_low'));

            return;
        }
        try {
            $change = $submissions->changePayout($this->maker(), $this->link(), (int) round((float) $this->newPayout * 100));
        } catch (\DomainException $e) {
            $this->addError('payout', MakerText::t($e->getMessage()));

            return;
        }
        $this->newPayout = '';
        session()->flash('maker_status', MakerText::t($change->status === MakerPayoutChange::APPLIED ? 'payout_applied' : 'payout_waiting'));
    }

    public function savePieces(MakerSubmissionService $submissions): void
    {
        $submissions->setPieces($this->maker(), $this->link(), max(0, (int) $this->pieces));
        session()->flash('maker_status', MakerText::t('pieces_saved'));
    }

    /** − and + next to the pieces: saved straight away */
    public function stepPieces(int $by, MakerSubmissionService $submissions): void
    {
        $this->pieces = (string) max(0, min(9999, (int) $this->pieces + $by));
        $submissions->setPieces($this->maker(), $this->link(), (int) $this->pieces);
    }

    public function togglePause(MakerSubmissionService $submissions): void
    {
        $link = $this->link();
        $submissions->pause($this->maker(), $link, $link->listing->status === ListingStatus::Active);
    }

    /** The customer price for the payout being typed. */
    public function previewPrice(): ?int
    {
        if (! is_numeric($this->newPayout) || (float) $this->newPayout <= 0) {
            return null;
        }
        $listing = $this->link()->listing;

        return (new PayoutCalculator(MakerSetting::current()))->priceForPayout(
            (int) round((float) $this->newPayout * 100),
            (float) ($listing->variant->product->vertical->gst_rate ?? 0),
            PayoutCalculator::chargedKg($listing->variant->weight, $listing->variant->dimensions),
        );
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $num = fn (?int $paise) => ltrim(MakerText::rupees($paise), '₹');
    $link = $this->link();
    $listing = $link->listing;
    $payout = app(\App\Makers\MakerSubmissionService::class)->currentPayout($link);
    $waiting = \App\Makers\Models\MakerPayoutChange::where('maker_listing_id', $link->id)->where('status', 'waiting')->latest('id')->first();
    $paused = $listing->status === \App\Enums\ListingStatus::Inactive;
    $left = app(\App\Makers\MakerSubmissionService::class)->priceChangesLeftToday($link);
    $card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
    $input = 'mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-lg dark:border-zinc-700 dark:bg-zinc-800';
@endphp

<div class="space-y-5" data-test="maker-on-sale">
    @php
        $product = $listing->variant?->product;
        $image = $product?->images()->orderBy('sort_order')->first();
        $submissionId = \App\Makers\Models\MakerSubmission::where('maker_listing_id', $link->id)->value('id');
    @endphp

    @if (session('maker_status'))
        <p class="rounded-xl bg-emerald-50 p-3 text-base font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('maker_status') }}</p>
    @endif

    {{-- What it is and what they get, at a glance --}}
    <section class="{{ $card }}">
        <div class="flex items-start gap-3">
            @if ($image)
                <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($image->path) }}" alt="" class="size-20 shrink-0 rounded-xl object-cover">
            @endif
            <div class="min-w-0 flex-1">
                <p class="break-words text-lg font-bold leading-snug">{{ $product?->title }}</p>
                <span class="mt-1.5 inline-block rounded-full px-2.5 py-1 text-sm font-semibold {{ $paused ? 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' }}">{{ $paused ? $t('paused') : $t('live') }}</span>
            </div>
        </div>
        <div class="mt-4 grid grid-cols-2 gap-3">
            <div class="rounded-xl bg-emerald-600 p-3 text-white">
                <p class="text-sm font-semibold opacity-90">{{ $t('calc_you_get') }}</p>
                <p class="text-2xl font-extrabold" data-test="maker-you-get">₹{{ $num($payout) }}</p>
                <p class="text-xs opacity-90">{{ $t('per_piece') }}</p>
            </div>
            <div class="rounded-xl bg-zinc-50 p-3 ring-1 ring-zinc-200 dark:bg-zinc-800/60 dark:ring-zinc-700">
                <p class="text-sm font-semibold text-zinc-600 dark:text-zinc-400">{{ $t('calc_price') }}</p>
                <p class="text-2xl font-extrabold" data-test="maker-price-now">₹{{ $num($listing->selling_price) }}</p>
            </div>
        </div>

        {{-- Selling on or off, as a switch --}}
        <button type="button" wire:click="togglePause" role="switch" aria-checked="{{ $paused ? 'false' : 'true' }}"
                class="mt-4 flex w-full items-center justify-between gap-3 rounded-xl bg-zinc-50 px-4 py-3 text-left dark:bg-zinc-800/60" data-test="maker-pause">
            <span>
                <span class="block text-base font-semibold">{{ $t('selling') }}</span>
                <span class="block text-sm text-zinc-600 dark:text-zinc-400">{{ $paused ? $t('restart') : $t('pause') }}</span>
            </span>
            <span class="relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition {{ $paused ? 'bg-zinc-300 dark:bg-zinc-600' : 'bg-emerald-600' }}">
                <span class="inline-block size-5 rounded-full bg-white shadow transition {{ $paused ? 'translate-x-1' : 'translate-x-6' }}"></span>
            </span>
        </button>
        @if ($paused)
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $t('paused_note') }}</p>
        @endif
    </section>

    {{-- Pieces ready: − and + save at once --}}
    <section class="{{ $card }}">
        <p class="text-base font-semibold">{{ $t('pieces_available') }}</p>
        <div class="mt-2 flex items-center gap-3" data-test="maker-pieces">
            <button type="button" wire:click="stepPieces(-1)" class="flex size-12 items-center justify-center rounded-full border border-zinc-300 text-2xl font-bold dark:border-zinc-700" aria-label="−1" data-test="maker-pieces-less">−</button>
            <input id="os-pieces" type="number" inputmode="numeric" min="0" wire:model="pieces" wire:change="savePieces" aria-label="{{ $t('pieces_available') }}" class="h-12 w-20 rounded-xl border border-zinc-300 bg-white text-center text-2xl font-extrabold dark:border-zinc-700 dark:bg-zinc-800" />
            <button type="button" wire:click="stepPieces(1)" class="flex size-12 items-center justify-center rounded-full bg-emerald-600 text-2xl font-bold text-white" aria-label="+1" data-test="maker-pieces-more">+</button>
        </div>
    </section>

    {{-- Changing what they get --}}
    <section class="{{ $card }} space-y-3">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-lg font-bold">{{ $t('change_payout') }}</h2>
            @if ($left > 0)
                <span class="shrink-0 rounded-full bg-sky-100 px-2.5 py-1 text-sm font-semibold text-sky-800 dark:bg-sky-950 dark:text-sky-300" data-test="maker-changes-left">{{ $t('changes_left_today', ['count' => $left]) }}</span>
            @endif
        </div>
        <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $t('payout_rule') }}</p>
        @if ($waiting)
            <p class="rounded-xl bg-amber-50 p-3 text-base text-amber-900 dark:bg-amber-950/40 dark:text-amber-200" data-test="maker-waiting-change">{{ $t('waiting_change', ['payout' => $num($waiting->new_payout_paise)]) }}</p>
        @endif
        @if ($left === 0)
            <p class="rounded-xl bg-zinc-100 p-3 text-base dark:bg-zinc-800" data-test="maker-limit-today">{{ $t('payout_limit_today') }}</p>
            @error('payout') <p class="text-base font-semibold text-red-600" data-test="maker-payout-error">{{ $message }}</p> @enderror
        @else
            <form wire:submit="changePayout" class="space-y-3">
                <div>
                    <label for="os-payout" class="block text-base font-semibold">{{ $t('new_payout') }}</label>
                    <input id="os-payout" type="number" inputmode="numeric" min="1" wire:model.live.debounce.500ms="newPayout" class="{{ $input }}" data-test="maker-new-payout" />
                    @php($preview = $this->previewPrice())
                    @if ($preview)
                        <p class="mt-1 text-base text-zinc-600 dark:text-zinc-400">{{ $t('customer_pays', ['price' => '₹'.$num($preview)]) }}</p>
                    @endif
                    @error('payout') <p class="mt-1 text-base font-semibold text-red-600" data-test="maker-payout-error">{{ $message }}</p> @enderror
                </div>
                <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white hover:bg-emerald-700" data-test="maker-save-payout">{{ $t('save_payout') }}</button>
            </form>
        @endif
    </section>

    @if ($product && $listing->variant?->upid && ! $paused)
        <a href="{{ route('product.show', ['slug' => $product->slug, 'upid' => $listing->variant->upid]) }}" class="flex items-center gap-3 rounded-2xl bg-white px-4 py-3.5 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="maker-see-on-shop">
            <flux:icon.shopping-bag class="size-6 text-zinc-500" />
            <span class="flex-1 text-base font-semibold">{{ $t('see_on_shop') }}</span>
            <flux:icon.arrow-top-right-on-square class="size-5 text-zinc-400" />
        </a>
    @endif
    @if ($submissionId)
        <a href="{{ route('maker.products.edit', $submissionId) }}" class="flex items-center gap-3 rounded-2xl bg-white px-4 py-3.5 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="maker-product-details">
            <flux:icon.document-text class="size-6 text-zinc-500" />
            <span class="flex-1 text-base font-semibold">{{ $t('product_details') }}</span>
            <flux:icon.chevron-right class="size-5 text-zinc-400" />
        </a>
    @endif
</div>

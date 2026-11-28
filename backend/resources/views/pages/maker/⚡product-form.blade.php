<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerSubmissionService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerSetting;
use App\Makers\Models\MakerSubmission;
use App\Makers\PayoutCalculator;
use App\Models\ProductImage;
use App\Models\Vertical;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * A maker adds a product of their own, or opens one they added (docs/prompts/artisan-makers.md, A4b). While it is a
 * draft or changes are asked they can change everything; "I want to get ₹___" shows the customer price it needs.
 * Once Khilauna sets the market price they accept it or keep their own.
 */
new #[Layout('layouts.maker')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public ?int $submissionId = null;

    public string $title = '';

    public string $description = '';

    public string $verticalId = '';

    public string $size = '';

    public string $material = '';

    public string $weightGrams = '';

    /** The packed box, cm: a big light piece is charged for its size */
    public string $boxLength = '';

    public string $boxWidth = '';

    public string $boxHeight = '';

    public string $piecesPerMonth = '';

    public string $daysToMake = '';

    public string $payout = '';

    public bool $madeByHand = false;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $newPhotos = [];

    /** @var list<string> MakerText keys of what is missing to send it */
    public array $missing = [];

    public function mount(?int $submission = null): void
    {
        $maker = $this->maker();
        if ($submission !== null) {
            $found = MakerSubmission::where('maker_id', $maker->id)->findOrFail($submission);
            $this->submissionId = $found->id;
            $this->fillFrom($found);
        }
    }

    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    public function submission(): ?MakerSubmission
    {
        return $this->submissionId !== null ? MakerSubmission::where('maker_id', $this->maker()->id)->find($this->submissionId) : null;
    }

    /** Photos are saved as soon as they are chosen, so they show straight away. */
    public function updatedNewPhotos(MakerSubmissionService $submissions): void
    {
        $this->validate(
            ['newPhotos.*' => ProductImage::UPLOAD_RULES],
            collect(ProductImage::UPLOAD_MESSAGES)->mapWithKeys(fn ($message, $rule) => ["newPhotos.*.{$rule}" => $message])->all(),
        );
        $this->store($submissions, $this->newPhotos);
        $this->newPhotos = [];
    }

    public function removePhoto(int $index, MakerSubmissionService $submissions): void
    {
        $submission = $this->submission();
        if ($submission !== null) {
            $this->guard(fn () => $submissions->removePhoto($this->maker(), $submission, $index));
        }
    }

    public function setMainPhoto(int $index, MakerSubmissionService $submissions): void
    {
        $submission = $this->submission();
        if ($submission !== null) {
            $this->guard(fn () => $submissions->setMainPhoto($this->maker(), $submission, $index));
        }
    }

    public function save(MakerSubmissionService $submissions): void
    {
        $before = $this->submission()?->status;
        if ($this->store($submissions)) {
            $back = in_array($before, [MakerSubmission::PRICED, MakerSubmission::ANSWERED], true) && $this->submission()?->status === MakerSubmission::SUBMITTED;
            session()->flash('maker_status', MakerText::t($back ? 'back_to_review' : 'saved'));
        }
    }

    public function send(MakerSubmissionService $submissions): void
    {
        $current = $this->submission();
        // Already sent: the main button saves the change (or, on a live product opened for changes, sends it)
        if ($current !== null && ! $current->editable()) {
            if ($current->unlockedLive()) {
                $this->sendChanges($submissions);
            } else {
                $this->save($submissions);
            }

            return;
        }
        if (! $this->store($submissions) || ($submission = $this->submission()) === null) {
            return;
        }
        $this->missing = [];
        $this->guard(function () use ($submissions, $submission) {
            $this->missing = $submissions->submit($this->maker(), $submission);
        });
        if ($this->missing === [] && ! $this->getErrorBag()->any()) {
            session()->flash('maker_status', MakerText::t('sent'));
            $this->redirectRoute('maker.products');
        }
    }

    /** A live product opened for changes: save, then send the words and photos to Khilauna's check. */
    public function sendChanges(MakerSubmissionService $submissions): void
    {
        if (! $this->store($submissions) || ($submission = $this->submission()) === null) {
            return;
        }
        $this->missing = [];
        $this->guard(function () use ($submissions, $submission) {
            $this->missing = $submissions->sendLiveChanges($this->maker(), $submission);
        });
        if ($this->missing === [] && ! $this->getErrorBag()->any()) {
            session()->flash('maker_status', MakerText::t('changes_sent'));
            $this->redirectRoute('maker.products');
        }
    }

    public function answer(string $choice, MakerSubmissionService $submissions): void
    {
        $submission = $this->submission();
        abort_if($submission === null, 404);
        $this->guard(fn () => $submissions->answer($this->maker(), $submission, $choice));
    }

    /**
     * The customer price for what the maker asks, and the full sum, as they type.
     *
     * @return array{price: int, gst: int, fee: int, gateway: int, gateway_gst: int, shipping: int, payout: int}|null
     */
    public function preview(): ?array
    {
        $payout = (int) round((float) $this->payout * 100);
        $vertical = is_numeric($this->verticalId) ? Vertical::find((int) $this->verticalId) : null;
        if ($payout <= 0 || $vertical === null || ! is_numeric($this->weightGrams) || (int) $this->weightGrams <= 0) {
            return null;
        }
        $calc = new PayoutCalculator(MakerSetting::current());
        $box = is_numeric($this->boxLength) && is_numeric($this->boxWidth) && is_numeric($this->boxHeight)
            ? ['length' => (int) $this->boxLength, 'width' => (int) $this->boxWidth, 'height' => (int) $this->boxHeight] : null;
        $weight = PayoutCalculator::chargedKg((int) $this->weightGrams / 1000, $box);
        $price = $calc->priceForPayout($payout, (float) $vertical->gst_rate, $weight);

        return $price === null ? null : $calc->breakdown($price, (float) $vertical->gst_rate, $weight);
    }

    /** @param  list<\Illuminate\Http\UploadedFile>  $photos */
    protected function store(MakerSubmissionService $submissions, array $photos = []): bool
    {
        $this->resetErrorBag();

        return $this->guard(function () use ($submissions, $photos) {
            $saved = $submissions->saveDraft($this->maker(), $this->submission(), [
                'title' => $this->title, 'description' => $this->description, 'vertical_id' => $this->verticalId,
                'size' => $this->size, 'material' => $this->material, 'weight_grams' => $this->weightGrams,
                'box_length_cm' => $this->boxLength, 'box_width_cm' => $this->boxWidth, 'box_height_cm' => $this->boxHeight,
                'pieces_per_month' => $this->piecesPerMonth, 'days_to_make' => $this->daysToMake,
                'asked_payout_paise' => is_numeric($this->payout) ? (int) round((float) $this->payout * 100) : null,
                'made_by_hand' => $this->madeByHand,
            ], $photos);
            if ($this->submissionId === null) {
                $this->submissionId = $saved->id;
            }
        });
    }

    protected function guard(callable $step): bool
    {
        try {
            $step();

            return true;
        } catch (\DomainException $e) {
            $this->addError('form', MakerText::t($e->getMessage()));

            return false;
        }
    }

    protected function fillFrom(MakerSubmission $s): void
    {
        $this->title = (string) $s->title;
        $this->description = (string) $s->description;
        $this->verticalId = (string) ($s->vertical_id ?? '');
        $this->size = (string) $s->size;
        $this->material = (string) $s->material;
        $this->weightGrams = (string) ($s->weight_grams ?? '');
        $this->boxLength = (string) ($s->box_length_cm ?? '');
        $this->boxWidth = (string) ($s->box_width_cm ?? '');
        $this->boxHeight = (string) ($s->box_height_cm ?? '');
        $this->piecesPerMonth = (string) ($s->pieces_per_month ?? '');
        $this->daysToMake = (string) ($s->days_to_make ?? '');
        // Once Khilauna agreed it, the box starts at what they really get, so the page shows one amount
        $agreed = in_array($s->status, [MakerSubmission::SENT_TO_SELLER, MakerSubmission::APPROVED], true) && $s->makerListing !== null
            ? app(MakerSubmissionService::class)->currentPayout($s->makerListing) : $s->asked_payout_paise;
        $this->payout = $agreed !== null ? rtrim(rtrim(number_format($agreed / 100, 2, '.', ''), '0'), '.') : '';
        $this->madeByHand = $s->made_by_hand_declared_at !== null;
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $r = fn (?int $paise) => MakerText::rupees($paise);
    $maker = $this->maker();
    $submission = $this->submission();
    $editable = $submission === null || $submission->canEdit();
    $draft = $submission === null || $submission->editable();
    $locked = $submission?->lockedFields() ?? [];
    $off = fn (string $field) => ! $editable || in_array($field, $locked, true);
    $types = \App\Models\Vertical::whereIn('id', app(\App\Makers\MakerSubmissionService::class)->productTypeIds($maker))->orderBy('name')->get(['id', 'name']);
    $card = 'rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900';
    $input = 'mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-base disabled:bg-zinc-100 dark:border-zinc-700 dark:bg-zinc-800 dark:disabled:bg-zinc-900';
    $label = 'block text-base font-semibold';
    $hint = 'mt-1 text-sm text-zinc-500';
    $step = fn (int $n) => '<span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-sm font-extrabold text-white">'.$n.'</span>';
@endphp

<div class="space-y-5" data-test="maker-product-form">
    @php
        $stage = match ($submission?->status) {
            'submitted', 'changes_requested' => 1,
            'priced', 'answered' => 2,
            'sent_to_seller' => 3,
            'approved' => 4,
            default => 0,
        };
        $stages = ['prog_sent', 'prog_priced', 'prog_seller', 'prog_live'];
    @endphp
    <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="maker-progress">
        <div>
            <p class="line-clamp-2 break-words text-lg font-bold leading-snug">{{ $submission && filled($submission->title) ? $submission->title : $t('new_product') }}</p>
            <span class="mt-1.5 inline-block rounded-full px-2.5 py-1 text-sm font-semibold {{ $submission?->status === 'rejected' ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' : 'bg-zinc-100 dark:bg-zinc-800' }}">{{ $submission ? $t('st_'.$submission->status) : $t('st_draft') }}</span>
        </div>
        <ol class="mt-4 grid grid-cols-4 gap-1">
            @foreach ($stages as $i => $key)
                @php
                    $done = $stage >= $i + 1;
                @endphp
                <li class="text-center">
                    <span class="mx-auto block h-1.5 rounded-full {{ $done ? 'bg-emerald-600' : 'bg-zinc-200 dark:bg-zinc-700' }}"></span>
                    <span class="mt-1.5 block text-xs font-semibold {{ $done ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-500' }}">{{ $t($key) }}</span>
                </li>
            @endforeach
        </ol>
    </div>

    @if (session('maker_status'))
        <p class="rounded-xl bg-emerald-50 p-3 text-base font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('maker_status') }}</p>
    @endif
    @error('form') <p class="rounded-xl bg-red-50 p-3 text-base font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300" data-test="maker-form-error">{{ $message }}</p> @enderror
    @if ($missing !== [])
        <ul class="list-disc space-y-1 rounded-xl bg-amber-50 p-3 pl-8 text-base text-amber-900 dark:bg-amber-950/40 dark:text-amber-200" data-test="maker-missing">
            @foreach ($missing as $key) <li>{{ $t($key) }}</li> @endforeach
        </ul>
    @endif

    @if ($submission && filled($submission->review_note) && in_array($submission->status, ['changes_requested', 'rejected'], true))
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950/30">
            <p class="text-sm font-bold text-amber-900 dark:text-amber-200">{{ $t('review_note') }}</p>
            <p class="mt-1 whitespace-pre-line text-base">{{ $submission->review_note }}</p>
        </div>
    @endif

    {{-- Market price set: the maker answers --}}
    @if ($submission && in_array($submission->status, ['priced', 'answered'], true) && $submission->market_price_paise)
        @php
            $svc = app(\App\Makers\MakerSubmissionService::class);
            $askedPrice = $svc->priceForAsked($submission);
            $marketPayout = $svc->breakdownAt($submission, $submission->market_price_paise)['payout'];
            $num = fn (?int $paise) => ltrim(MakerText::rupees($paise), '₹');
        @endphp
        <section class="{{ $card }} border-emerald-300 dark:border-emerald-800" data-test="maker-market-price">
            <h2 class="text-lg font-bold">{{ $t('priced_title') }}</h2>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400" data-test="maker-edit-priced">{{ $t('edit_priced') }}</p>
            <p class="mt-2 text-base">{{ $t('you_asked', ['asked' => $num($submission->asked_payout_paise), 'price' => $num($askedPrice)]) }}</p>
            <p class="mt-1 text-lg font-bold">{{ $t('market_line', ['market' => $num($submission->market_price_paise), 'payout' => $num($marketPayout)]) }}</p>
            @if ($submission->status === 'priced')
                <div class="mt-4 grid gap-3">
                    <button type="button" wire:click="answer('market')" class="w-full rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700" data-test="maker-accept">{{ $t('accept', ['payout' => $num($marketPayout)]) }}</button>
                    <button type="button" wire:click="answer('own')" class="w-full rounded-xl border border-zinc-300 px-4 py-3 text-base font-semibold dark:border-zinc-700" data-test="maker-keep">{{ $t('keep', ['asked' => $num($submission->asked_payout_paise)]) }}</button>
                </div>
            @else
                <p class="mt-3 rounded-xl bg-zinc-100 p-3 text-base dark:bg-zinc-800">{{ $submission->maker_choice === 'market' ? $t('answered_market') : $t('answered_own') }}</p>
            @endif
        </section>
    @elseif ($submission && $submission->status === 'submitted')
        <p class="rounded-xl bg-sky-50 p-3 text-base text-sky-900 dark:bg-sky-950/40 dark:text-sky-200" data-test="maker-waiting-review">{{ $t('waiting_review') }}</p>
    @elseif ($submission && $submission->status === 'sent_to_seller')
        <p class="rounded-xl bg-sky-50 p-3 text-base text-sky-900 dark:bg-sky-950/40 dark:text-sky-200" data-test="maker-sent-to-seller">{{ $t('edit_sent_to_seller') }}</p>
        @php
            $sellerLink = $submission->makerListing;
            $waitingChange = $sellerLink ? \App\Makers\Models\MakerPayoutChange::where('maker_listing_id', $sellerLink->id)->where('status', 'waiting')->latest('id')->first() : null;
            $num = fn (?int $paise) => ltrim(MakerText::rupees($paise), '₹');
        @endphp
        @if ($waitingChange)
            <p class="rounded-xl bg-amber-50 p-3 text-base text-amber-900 dark:bg-amber-950/40 dark:text-amber-200" data-test="maker-waiting-change">{{ $t('waiting_change', ['payout' => $num($waitingChange->new_payout_paise)]) }}</p>
        @endif
    @elseif ($submission && $submission->unlockedLive())
        <div class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 dark:border-emerald-800 dark:bg-emerald-950/30" data-test="maker-unlocked">
            <p class="text-base font-semibold text-emerald-900 dark:text-emerald-200">{{ $t('edit_unlocked') }}</p>
            @if (filled($submission->edit_unlock_note))
                <p class="mt-2 text-sm font-bold">{{ $t('review_note') }}</p>
                <p class="whitespace-pre-line text-base">{{ $submission->edit_unlock_note }}</p>
            @endif
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $t('locked_live') }}</p>
        </div>
    @elseif ($submission && $submission->status === 'approved' && $submission->maker_listing_id)
        <a href="{{ route('maker.on-sale', $submission->maker_listing_id) }}" class="block rounded-xl bg-emerald-600 px-4 py-3.5 text-center text-lg font-bold text-white">{{ $t('see_on_sale') }}</a>
    @endif

    <form wire:submit="send" class="space-y-5">
        <section class="{{ $card }} space-y-3">
            <h2 class="flex items-center gap-2 text-lg font-bold">{!! $step(1) !!} {{ $t('f_photos') }}</h2>
            <p class="{{ $hint }}">{{ $t('f_photos_hint') }}</p>
            @if ($submission && count($submission->photoList()) > 1)
                <p class="{{ $hint }}">{{ $t('main_photo_hint') }}</p>
            @endif
            @if ($submission && $submission->photoList() !== [])
                <div class="grid grid-cols-3 gap-2">
                    @foreach ($submission->photoList() as $i => $path)
                        <div class="relative" wire:key="photo-{{ $i }}-{{ md5($path) }}">
                            {{-- The version in the address shows the right picture after the order changes --}}
                            <img src="{{ route('maker.photo', [$submission->id, $i]) }}?v={{ substr(md5($path), 0, 8) }}" alt="{{ $t('f_photos') }} {{ $i + 1 }}" class="aspect-square w-full rounded-xl object-cover {{ $i === 0 ? 'ring-4 ring-amber-400' : '' }}" loading="lazy">
                            @if ($i === 0)
                                <span class="absolute bottom-1 left-1 rounded-full bg-amber-400 px-2 py-0.5 text-xs font-bold text-zinc-900" data-test="maker-main-photo">★ {{ $t('main_photo') }}</span>
                            @elseif ($editable)
                                <button type="button" wire:click="setMainPhoto({{ $i }})" class="absolute bottom-1 left-1 right-1 rounded-full bg-white/90 px-2 py-1 text-xs font-bold text-zinc-900" data-test="maker-make-main-{{ $i }}">☆ {{ $t('make_main') }}</button>
                            @endif
                            @if ($editable)
                                <button type="button" wire:click="removePhoto({{ $i }})" wire:confirm="{{ $t('remove_confirm') }}" class="absolute right-1 top-1 flex size-8 items-center justify-center rounded-full bg-black/70 text-white" aria-label="{{ $t('remove') }}" data-test="maker-remove-photo-{{ $i }}"><flux:icon.trash class="size-4" /></button>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($editable && count($submission?->photoList() ?? []) < \App\Makers\Models\MakerSubmission::MAX_PHOTOS)
                <div class="grid grid-cols-2 gap-2">
                    <label class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-emerald-500 px-3 py-4 text-base font-bold text-emerald-700 dark:text-emerald-400">
                        <flux:icon.camera class="size-7" /> {{ $t('take_photo') }}
                        <input type="file" wire:model="newPhotos" multiple accept="image/jpeg,image/png,image/webp" capture="environment" class="sr-only" data-test="maker-photos-camera" />
                    </label>
                    <label class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-emerald-500 px-3 py-4 text-base font-bold text-emerald-700 dark:text-emerald-400">
                        <flux:icon.photo class="size-7" /> {{ $t('choose_photos') }}
                        <input type="file" wire:model="newPhotos" multiple accept="image/jpeg,image/png,image/webp" class="sr-only" data-test="maker-photos" />
                    </label>
                </div>
                <p wire:loading wire:target="newPhotos" class="text-sm text-zinc-500">…</p>
                @foreach (collect($errors->get('newPhotos.*'))->flatten()->unique() as $message)
                    <p class="text-sm text-red-600">{{ $message }}</p>
                @endforeach
            @endif
        </section>

        <section class="{{ $card }} space-y-4">
            <h2 class="flex items-center gap-2 text-lg font-bold">{!! $step(2) !!} {{ $t('step_about') }}</h2>
            <p class="rounded-xl bg-sky-50 p-3 text-base font-semibold text-sky-900 dark:bg-sky-950/40 dark:text-sky-200" data-test="maker-english-note">{{ $t('english_note') }}</p>
            <div>
                <label for="mp-title" class="{{ $label }}">{{ $t('f_title') }}</label>
                <input id="mp-title" lang="en" spellcheck="true" type="text" wire:model="title" maxlength="150" @disabled(! $editable) class="{{ $input }}" />
                <p class="{{ $hint }}">{{ $t('f_title_hint') }}</p>
            </div>
            <div>
                <label for="mp-desc" class="{{ $label }}">{{ $t('f_description') }}</label>
                <textarea id="mp-desc" lang="en" spellcheck="true" rows="4" wire:model="description" maxlength="3000" @disabled(! $editable) class="{{ $input }}"></textarea>
                <p class="{{ $hint }}">{{ $t('f_description_hint') }}</p>
            </div>
            <div>
                <label for="mp-type" class="{{ $label }}">{{ $t('f_type') }}</label>
                <select id="mp-type" wire:model.live="verticalId" @disabled($off('vertical_id')) class="{{ $input }}" data-test="maker-type">
                    <option value="">{{ $t('f_pick_type') }}</option>
                    @foreach ($types as $type)
                        <option value="{{ $type->id }}">{{ $type->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="mp-size" class="{{ $label }}">{{ $t('f_size') }}</label>
                <input id="mp-size" lang="en" spellcheck="true" type="text" wire:model="size" maxlength="100" @disabled(! $editable) class="{{ $input }}" placeholder="{{ $t('f_size_hint') }}" />
            </div>
            <div>
                <label for="mp-material" class="{{ $label }}">{{ $t('f_material') }}</label>
                <input id="mp-material" lang="en" spellcheck="true" type="text" wire:model="material" maxlength="150" @disabled(! $editable) class="{{ $input }}" placeholder="{{ $t('f_material_hint') }}" />
            </div>
            @if ($maker->tax_model === 'unregistered_handmade')
                <label class="flex items-start gap-3 text-base">
                    <input type="checkbox" wire:model="madeByHand" @disabled($off('made_by_hand')) class="mt-1 size-5 rounded border-zinc-300" />
                    {{ $t('f_handmade') }}
                </label>
            @endif
        </section>

        <section class="{{ $card }} space-y-4">
            <h2 class="flex items-center gap-2 text-lg font-bold">{!! $step(3) !!} {{ $t('step_box') }}</h2>
            <div>
                <label for="mp-weight" class="{{ $label }}">{{ $t('f_weight') }}</label>
                <input id="mp-weight" type="number" inputmode="numeric" min="1" wire:model.live.debounce.500ms="weightGrams" @disabled($off('weight_grams')) class="{{ $input }}" />
            </div>
            <div data-test="maker-box">
                <p class="{{ $label }}">{{ $t('f_box') }}</p>
                <div class="mt-1 grid grid-cols-3 gap-2">
                    <input type="number" inputmode="numeric" min="1" wire:model.live.debounce.500ms="boxLength" @disabled($off('box_length_cm')) class="{{ $input }}" placeholder="{{ $t('f_box_l') }}" aria-label="{{ $t('f_box_l') }}" />
                    <input type="number" inputmode="numeric" min="1" wire:model.live.debounce.500ms="boxWidth" @disabled($off('box_length_cm')) class="{{ $input }}" placeholder="{{ $t('f_box_w') }}" aria-label="{{ $t('f_box_w') }}" />
                    <input type="number" inputmode="numeric" min="1" wire:model.live.debounce.500ms="boxHeight" @disabled($off('box_length_cm')) class="{{ $input }}" placeholder="{{ $t('f_box_h') }}" aria-label="{{ $t('f_box_h') }}" />
                </div>
                <p class="mt-1 text-sm text-zinc-500">{{ $t('f_box_hint') }}</p>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label for="mp-pieces" class="{{ $label }}">{{ $t('f_pieces') }}</label>
                    <input id="mp-pieces" type="number" inputmode="numeric" min="1" wire:model="piecesPerMonth" @disabled(! $editable) class="{{ $input }}" />
                </div>
                <div>
                    <label for="mp-days" class="{{ $label }}">{{ $t('f_days') }}</label>
                    <input id="mp-days" type="number" inputmode="numeric" min="1" wire:model="daysToMake" @disabled(! $editable) class="{{ $input }}" />
                </div>
            </div>
        </section>

        <section class="{{ $card }} space-y-3">
            <h2 class="flex items-center gap-2 text-lg font-bold">{!! $step(4) !!} {{ $t('step_price') }}</h2>
            <label for="mp-payout" class="{{ $label }}">{{ $t('f_payout') }}</label>
            <input id="mp-payout" type="number" inputmode="numeric" min="1" wire:model.live.debounce.500ms="payout" @disabled($off('asked_payout_paise')) class="{{ $input }} text-2xl font-bold" data-test="maker-payout" />
            @php
                $p = $this->preview();
                $agreedLink = $submission && in_array($submission->status, ['sent_to_seller', 'approved'], true) ? $submission->makerListing : null;
                $agreed = $agreedLink ? app(\App\Makers\MakerSubmissionService::class)->currentPayout($agreedLink) : null;
                $typed = is_numeric($payout) ? (int) round((float) $payout * 100) : null;
                // Unchanged after Khilauna agreed it: what they get and the price on the product; else the sum for what they type
                $useAgreed = $agreed !== null && $typed === $agreed;
                $bigGet = $useAgreed ? $agreed : ($p['payout'] ?? null);
                $bigPrice = $useAgreed ? (int) $agreedLink->listing->selling_price : ($p['price'] ?? null);
            @endphp
            <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60" data-test="maker-calc">
                @if ($bigGet === null)
                    <p class="text-base text-zinc-500">{{ $t('calc_none') }}</p>
                @else
                    <div class="grid grid-cols-2 gap-3">
                        <div class="rounded-xl bg-emerald-600 p-3 text-white">
                            <p class="text-sm font-semibold opacity-90">{{ $t('calc_you_get') }}</p>
                            <p class="text-2xl font-extrabold" data-test="maker-you-get">{{ $r($bigGet) }}</p>
                            <p class="text-xs opacity-90">{{ $t('per_piece') }}</p>
                        </div>
                        <div class="rounded-xl bg-white p-3 ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-700">
                            <p class="text-sm font-semibold text-zinc-600 dark:text-zinc-400">{{ $t('calc_price') }}</p>
                            <p class="text-2xl font-extrabold" data-test="maker-calc-price">{{ $r($bigPrice) }}</p>
                        </div>
                    </div>
                    @if (! $useAgreed && $typed !== null && $bigGet > $typed)
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400" data-test="maker-rounded-more">{{ $t('rounded_more') }}</p>
                    @endif
                @endif
                @if ($p !== null)
                    <details class="mt-3">
                        <summary class="cursor-pointer text-base font-semibold text-emerald-700 dark:text-emerald-400">{{ $t('see_how') }}</summary>
                    <table class="mt-3 w-full text-base">
                        <tr><td class="py-0.5 text-zinc-600 dark:text-zinc-400">{{ $t('calc_price') }}</td><td class="whitespace-nowrap pl-3 text-right">{{ $r($p['price']) }}</td></tr>
                        <tr><td class="py-0.5 text-zinc-600 dark:text-zinc-400">{{ $t('calc_gst') }}</td><td class="whitespace-nowrap pl-3 text-right">−{{ $r($p['gst']) }}</td></tr>
                        <tr><td class="py-0.5 text-zinc-600 dark:text-zinc-400">{{ $t('calc_fee') }}</td><td class="whitespace-nowrap pl-3 text-right">−{{ $r($p['fee']) }}</td></tr>
                        <tr><td class="py-0.5 text-zinc-600 dark:text-zinc-400">{{ $t('calc_gateway') }}</td><td class="whitespace-nowrap pl-3 text-right">−{{ $r($p['gateway']) }}</td></tr>
                        <tr><td class="py-0.5 text-zinc-600 dark:text-zinc-400">{{ $t('calc_gateway_gst') }}</td><td class="whitespace-nowrap pl-3 text-right">−{{ $r($p['gateway_gst']) }}</td></tr>
                        <tr><td class="py-0.5 text-zinc-600 dark:text-zinc-400">{{ $t('calc_shipping') }}</td><td class="whitespace-nowrap pl-3 text-right">−{{ $r($p['shipping']) }}</td></tr>
                        <tr class="border-t border-zinc-200 font-bold dark:border-zinc-700"><td class="pt-1.5">{{ $t('calc_you_get') }}</td><td class="whitespace-nowrap pl-3 pt-1.5 text-right" data-test="maker-calc-payout">{{ $r($p['payout']) }}</td></tr>
                    </table>
                    </details>
                @endif
            </div>
        </section>

        @if ($editable)
        <div class="sticky z-20 -mx-4 border-t border-zinc-200 bg-zinc-100/95 px-4 py-3 backdrop-blur dark:border-zinc-800 dark:bg-zinc-950/95" style="bottom: calc(4.5rem + env(safe-area-inset-bottom))" data-test="maker-actions">
        @if ($draft)
            <div class="grid grid-cols-3 gap-2">
                <button type="button" wire:click="save" class="rounded-xl border border-zinc-300 bg-white px-3 py-3 text-base font-semibold dark:border-zinc-700 dark:bg-zinc-900" data-test="maker-save">{{ $t('save_draft') }}</button>
                <button type="submit" class="col-span-2 rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white hover:bg-emerald-700" wire:loading.attr="disabled" data-test="maker-send">{{ $t('send_review') }}</button>
            </div>
        @elseif ($submission->unlockedLive())
            <div class="grid grid-cols-3 gap-2">
                <button type="button" wire:click="save" class="rounded-xl border border-zinc-300 bg-white px-3 py-3 text-base font-semibold dark:border-zinc-700 dark:bg-zinc-900" data-test="maker-save">{{ $t('save_changes') }}</button>
                <button type="submit" class="col-span-2 rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white hover:bg-emerald-700" wire:loading.attr="disabled" data-test="maker-send-changes">{{ $t('send_changes') }}</button>
            </div>
        @elseif ($editable)
            <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white hover:bg-emerald-700" wire:loading.attr="disabled" data-test="maker-save-changes">{{ $t('save_changes') }}</button>
        @endif
        </div>
        @endif
    </form>
</div>

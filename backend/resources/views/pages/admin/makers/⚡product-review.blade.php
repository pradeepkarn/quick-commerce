<?php

namespace App\Livewire\Admin;

use App\Enums\BrandStatus;
use App\Makers\MakerSubmissionService;
use App\Makers\Models\MakerSubmission;
use App\Models\Brand;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Reviewing a product a maker added (docs/prompts/artisan-makers.md, A4b): tidy the words and type, set the market
 * price (the maker then sees what they would get), ask for changes, not accept, or send it to the maker's seller as a
 * draft (A5a), which goes live only after that seller submits it and it passes the normal product QC.
 */
new #[Layout('layouts.admin')] class extends Component {
    #[Locked]
    public int $submissionId;

    public string $title = '';

    public string $description = '';

    public string $verticalId = '';

    public string $marketPrice = '';

    /** Packed weight (g) and box (cm), correctable before pricing */
    public string $weightGrams = '';

    public string $boxLength = '';

    public string $boxWidth = '';

    public string $boxHeight = '';

    public string $note = '';

    /** What admin asks the maker to change when opening a live product */
    public string $unlockNote = '';

    public string $brandId = '';

    public string $sellAt = 'market';

    public function mount(MakerSubmission $submission): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
        $this->submissionId = $submission->id;
        $this->title = (string) $submission->title;
        $this->description = (string) $submission->description;
        $this->verticalId = (string) ($submission->vertical_id ?? '');
        $this->marketPrice = $submission->market_price_paise !== null ? (string) ($submission->market_price_paise / 100) : '';
        $this->weightGrams = (string) ($submission->weight_grams ?? '');
        $this->boxLength = (string) ($submission->box_length_cm ?? '');
        $this->boxWidth = (string) ($submission->box_width_cm ?? '');
        $this->boxHeight = (string) ($submission->box_height_cm ?? '');
        $this->sellAt = $submission->maker_choice === 'market' ? 'market' : 'own';
        $this->brandId = (string) (Brand::where('status', BrandStatus::Approved)->where('name', 'like', '%handmade%')->value('id') ?? '');
    }

    public function submission(): MakerSubmission
    {
        return MakerSubmission::with('maker', 'vertical')->findOrFail($this->submissionId);
    }

    public function saveWords(MakerSubmissionService $svc): void
    {
        $this->run('makers.submission_edited', fn () => $svc->editByAdmin($this->submission(), ['title' => $this->title, 'description' => $this->description, 'vertical_id' => $this->verticalId]), 'Saved.');
    }

    public function savePacking(MakerSubmissionService $svc): void
    {
        $this->run('makers.submission_packing', fn () => $svc->setPackingByAdmin($this->submission(), [
            'weight_grams' => $this->weightGrams, 'box_length_cm' => $this->boxLength, 'box_width_cm' => $this->boxWidth, 'box_height_cm' => $this->boxHeight,
        ]), 'Packing saved. Shipping is charged on the box size or the weight, whichever is more.');
    }

    public function unlockEdit(MakerSubmissionService $svc): void
    {
        $this->run('makers.submission_unlocked', fn () => $svc->unlockForEdit($this->submission(), (int) auth('admin')->id(), $this->unlockNote), 'Opened for changes. The maker can change the words and photos; it stays on sale, and their changes come to product QC.');
        $this->unlockNote = '';
    }

    public function lockEdit(MakerSubmissionService $svc): void
    {
        $this->run('makers.submission_locked', fn () => $svc->lockEdit($this->submission()), 'Closed for changes again.');
    }

    public function setMarketPrice(MakerSubmissionService $svc): void
    {
        $this->run('makers.market_price_set', function () use ($svc) {
            $svc->editByAdmin($this->submission(), ['title' => $this->title, 'description' => $this->description, 'vertical_id' => $this->verticalId]);
            $svc->setMarketPrice($this->submission(), (int) auth('admin')->id(), (int) round((float) $this->marketPrice * 100));
        }, 'Market price set. The maker now sees what they would get and answers.');
    }

    public function requestChanges(MakerSubmissionService $svc): void
    {
        $this->run('makers.changes_requested', fn () => $svc->requestChanges($this->submission(), (int) auth('admin')->id(), $this->note), 'Sent back to the maker with your note.');
    }

    public function reject(MakerSubmissionService $svc): void
    {
        $this->run('makers.submission_rejected', fn () => $svc->reject($this->submission(), (int) auth('admin')->id(), $this->note), 'Not accepted. The maker sees your note.');
    }

    public function approve(MakerSubmissionService $svc): void
    {
        $this->run('makers.submission_approved', function () use ($svc) {
            $admin = auth('admin')->user();
            abort_unless($admin instanceof \App\Models\Admin, 403);
            if (in_array($this->submission()->status, [MakerSubmission::SUBMITTED, MakerSubmission::ANSWERED], true)) {
                $svc->editByAdmin($this->submission(), ['title' => $this->title, 'description' => $this->description, 'vertical_id' => $this->verticalId]);
            }
            $svc->approve($this->submission(), $admin, $this->sellAt, (int) $this->brandId);
        }, 'Sent to the seller as a draft. Their team finishes it in Add Product (Continue draft) and submits it to QC; it goes live when you approve it in product QC.');
    }

    protected function run(string $event, callable $step, string $done): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->resetErrorBag();
        try {
            $step();
        } catch (\DomainException $e) {
            $this->addError('review', $e->getMessage());

            return;
        } catch (ValidationException $e) {
            $this->addError('review', collect($e->errors())->flatten()->first() ?? 'Something is missing.');

            return;
        }
        $submission = $this->submission();
        AdminActivityLogger::log($event, $submission->maker, ['submission_id' => $submission->id]);
        session()->flash('review_status', $done);
    }
}; ?>

@php
    $svc = app(\App\Makers\MakerSubmissionService::class);
    $s = $this->submission();
    $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::MAKERS_MANAGE);
    $reviewable = in_array($s->status, [MakerSubmission::SUBMITTED, MakerSubmission::PRICED, MakerSubmission::ANSWERED], true);
    $approvable = in_array($s->status, [MakerSubmission::SUBMITTED, MakerSubmission::ANSWERED], true);
    $types = \App\Models\Vertical::whereIn('id', $svc->productTypeIds($s->maker))->orderBy('name')->get(['id', 'name', 'gst_rate']);
    $brands = \App\Models\Brand::where('status', \App\Enums\BrandStatus::Approved)->orderBy('name')->get(['id', 'name']);
    $askedPrice = $svc->priceForAsked($s);
    $marketPaise = is_numeric($marketPrice) && (float) $marketPrice > 0 ? (int) round((float) $marketPrice * 100) : null;
    $atMarket = $marketPaise !== null ? $svc->breakdownAt($s, $marketPaise) : null;
    $rupees = fn (?int $paise) => $paise === null ? '—' : '₹'.number_format($paise / 100, 2);
    $input = 'mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 disabled:bg-zinc-50 disabled:text-zinc-700 dark:border-zinc-700 dark:disabled:bg-zinc-900 dark:disabled:text-zinc-200 dark:bg-zinc-800 dark:text-white';
    $label = 'text-xs font-bold text-zinc-700 dark:text-zinc-300';
    $card = 'rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900';
@endphp

<div class="space-y-6" data-test="maker-product-review">
    <div>
        <a href="{{ route('admin.makers.products.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Makers' products</a>
        <h1 class="mt-1 text-xl font-extrabold text-zinc-900 dark:text-white">{{ $s->title ?: 'Untitled' }}</h1>
        <p class="text-xs text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">
            {{ MakerSubmission::STATUSES[$s->status] ?? $s->status }} ·
            by <a href="{{ route('admin.makers.show', $s->maker) }}" wire:navigate class="font-semibold text-sky-700 hover:underline dark:text-sky-400">{{ $s->maker->name }}</a>{{ $s->maker->district ? ', '.$s->maker->district : '' }}
            @if ($s->submitted_at) · sent @datetime($s->submitted_at) @endif
            @if ($s->edited_after_send_at) · <span class="font-semibold text-amber-700 dark:text-amber-400" data-test="edited-after-send">edited after sending @datetime($s->edited_after_send_at)</span> @endif
        </p>
    </div>

    @if (session('review_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('review_status') }}</p>
    @endif
    @error('review') <p class="rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300" data-test="review-error">{{ $message }}</p> @enderror

    @if ($s->status === MakerSubmission::APPROVED && $s->product)
        <div class="space-y-3 rounded-lg bg-emerald-50 p-3 text-xs dark:bg-emerald-950/40" data-test="on-sale">
            <p>On sale since @datetime($s->approved_at). Product: <span class="font-semibold">{{ $s->product->title }}</span> (#{{ $s->product_id }}).</p>
            @if ($s->edit_unlocked_at)
                <div class="flex flex-wrap items-center justify-between gap-2" data-test="edit-unlocked">
                    <p class="font-semibold text-emerald-900 dark:text-emerald-200">Open for the maker to change since @datetime($s->edit_unlocked_at){{ $s->edit_unlock_note ? ': '.$s->edit_unlock_note : '' }}</p>
                    @if ($canManage)
                        <button type="button" wire:click="lockEdit" class="rounded-lg border border-zinc-300 bg-white px-3 py-1 font-semibold dark:border-zinc-700 dark:bg-zinc-900" data-test="lock-edit">Close for changes</button>
                    @endif
                </div>
            @elseif ($s->product->hasPendingEdit())
                <p class="font-semibold text-amber-800 dark:text-amber-300" data-test="edit-in-qc">The maker's changes are waiting in product QC. The product stays on sale meanwhile.</p>
            @elseif ($canManage)
                <form wire:submit="unlockEdit" class="flex flex-wrap items-end gap-2" data-test="unlock-form">
                    <label class="min-w-64 flex-1">What should the maker change? (optional, they see this)
                        <input type="text" maxlength="500" wire:model="unlockNote" class="{{ $input }}" placeholder="e.g. Add a photo of the back" />
                    </label>
                    <button type="submit" class="rounded-lg bg-zinc-900 px-3 py-2 font-semibold text-white dark:bg-white dark:text-zinc-900" data-test="unlock-edit">Let the maker edit</button>
                </form>
                <p class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">They can change the words and photos. Weight, box, type and price stay; price changes go through their on-sale page (2 a day).</p>
            @endif
        </div>
    @elseif ($s->status === MakerSubmission::SENT_TO_SELLER && $s->product)
        <p class="rounded-lg bg-sky-50 p-3 text-xs dark:bg-sky-950/40" data-test="sent-to-seller">Sent to the seller @datetime($s->reviewed_at) as a draft: <span class="font-semibold">{{ $s->product->title }}</span> (#{{ $s->product_id }}, {{ $s->product->qc_status->value }}). It goes live when you approve it in product QC.</p>
    @endif

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="{{ $card }} space-y-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">What the maker sent</h2>
            <div class="grid grid-cols-3 gap-2">
                @foreach ($s->photoList() as $i => $path)
                    <a href="{{ route('admin.makers.submission-photo', [$s, $i]) }}" target="_blank"><img src="{{ route('admin.makers.submission-photo', [$s, $i]) }}" alt="Photo {{ $i + 1 }}" class="aspect-square w-full rounded-lg object-cover" loading="lazy"></a>
                @endforeach
            </div>
            <dl class="grid grid-cols-2 gap-2 text-xs">
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Size</dt><dd>{{ $s->size ?: '—' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Made of</dt><dd>{{ $s->material ?: '—' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Weight packed</dt><dd>{{ $s->weight_grams ? $s->weight_grams.' g' : '—' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Packed box</dt><dd data-test="submission-box">{{ $s->boxCm() ? implode(' × ', $s->boxCm()).' cm' : '—' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Shipping charged on</dt><dd class="font-semibold" data-test="submission-charged">{{ $s->chargedKg() !== null ? number_format($s->chargedKg(), 2).' kg' : '—' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Pieces a month / days for one</dt><dd>{{ $s->pieces_per_month ?? '—' }} / {{ $s->days_to_make ?? '—' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Made by hand (declared)</dt><dd>{{ $s->made_by_hand_declared_at ? 'Yes, '.$s->made_by_hand_declared_at->format('d M Y') : 'No' }}</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">They want to get</dt><dd class="font-bold">{{ $rupees($s->asked_payout_paise) }} a piece</dd>
                <dt class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Customer price that needs</dt><dd class="font-bold" data-test="asked-price">{{ $rupees($askedPrice) }}</dd>
            </dl>
            @if ($reviewable && $canManage)
                <form wire:submit="savePacking" class="grid grid-cols-4 gap-2 text-xs" data-test="admin-packing">
                    <label>Weight (g)<input type="number" min="1" wire:model="weightGrams" class="mt-0.5 w-full rounded border border-zinc-300 px-2 py-1 dark:border-zinc-700 dark:bg-zinc-800" /></label>
                    <label>L (cm)<input type="number" min="1" wire:model="boxLength" class="mt-0.5 w-full rounded border border-zinc-300 px-2 py-1 dark:border-zinc-700 dark:bg-zinc-800" /></label>
                    <label>W (cm)<input type="number" min="1" wire:model="boxWidth" class="mt-0.5 w-full rounded border border-zinc-300 px-2 py-1 dark:border-zinc-700 dark:bg-zinc-800" /></label>
                    <label>H (cm)<input type="number" min="1" wire:model="boxHeight" class="mt-0.5 w-full rounded border border-zinc-300 px-2 py-1 dark:border-zinc-700 dark:bg-zinc-800" /></label>
                    <button type="submit" class="col-span-4 justify-self-end rounded-lg border border-zinc-300 px-3 py-1 font-semibold hover:bg-zinc-50 dark:border-zinc-700" data-test="save-packing">Save packing</button>
                </form>
            @endif
            @if ($s->maker_choice)
                <p class="rounded-lg bg-sky-50 p-3 text-xs dark:bg-sky-950/40" data-test="maker-answer">The maker {{ $s->maker_choice === 'market' ? 'accepted the market price' : 'keeps their own payout' }} (@datetime($s->answered_at)).</p>
            @endif
        </div>

        <div class="space-y-6">
            <div class="{{ $card }} space-y-3">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Words customers will see</h2>
                <div><label class="{{ $label }}" for="rv-title">Title</label><input id="rv-title" type="text" wire:model="title" @disabled(! $canManage || ! $reviewable) class="{{ $input }}" /></div>
                <div><label class="{{ $label }}" for="rv-desc">Description</label><textarea id="rv-desc" rows="5" wire:model="description" @disabled(! $canManage || ! $reviewable) class="{{ $input }}"></textarea></div>
                <div>
                    <label class="{{ $label }}" for="rv-type">Product type</label>
                    <select id="rv-type" wire:model.live="verticalId" @disabled(! $canManage || ! $reviewable) class="{{ $input }}">
                        @foreach ($types as $type)
                            <option value="{{ $type->id }}">{{ $type->name }} (GST {{ rtrim(rtrim((string) $type->gst_rate, '0'), '.') }}%)</option>
                        @endforeach
                    </select>
                </div>
                @if ($canManage && $reviewable)
                    <button type="button" wire:click="saveWords" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold dark:border-zinc-700">Save words</button>
                @endif
            </div>

            @if ($canManage && $reviewable)
                <div class="{{ $card }} space-y-3">
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Market price</h2>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">What similar pieces really sell for. The maker sees what they would get at it, and accepts it or keeps their own payout.</p>
                    <input type="number" step="1" min="1" wire:model.live.debounce.400ms="marketPrice" class="{{ $input }}" placeholder="₹" data-test="market-price" />
                    @if ($atMarket)
                        <table class="w-full text-xs" data-test="market-breakdown">
                            <tr><td class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">GST {{ rtrim(rtrim(number_format($atMarket['gst_rate'], 2), '0'), '.') }}% (we pay it)</td><td class="text-right">−{{ $rupees($atMarket['gst']) }}</td></tr>
                            <tr><td class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Khilauna fee {{ $atMarket['fee_percent'] }}%</td><td class="text-right">−{{ $rupees($atMarket['fee']) }}</td></tr>
                            <tr><td class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Payment gateway {{ $atMarket['gateway_percent'] }}% + GST {{ $atMarket['gateway_gst_percent'] }}% on it</td><td class="text-right">−{{ $rupees($atMarket['gateway'] + $atMarket['gateway_gst']) }}</td></tr>
                            <tr><td class="text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Shipping</td><td class="text-right">−{{ $rupees($atMarket['shipping']) }}</td></tr>
                            <tr class="font-bold"><td class="pt-1">The maker would get</td><td class="pt-1 text-right" data-test="market-payout">{{ $rupees($atMarket['payout']) }}</td></tr>
                        </table>
                    @endif
                    <button type="button" wire:click="setMarketPrice" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="set-market-price">Send market price to the maker</button>
                </div>

                @if ($approvable)
                    <div class="{{ $card }} space-y-3 border-emerald-300 dark:border-emerald-800">
                        @php
                            $makerSeller = \App\Models\SellerProfile::find($s->maker->sellerProfileId());
                        @endphp
                        <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Send to {{ $makerSeller?->store_name ?? 'the seller' }}'s products</h2>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400 dark:text-zinc-400">Makes a <strong>draft</strong> product in {{ $makerSeller?->store_name ?? 'the maker\'s seller' }}'s account with these photos and words, a listing with pieces a month as stock and the maker's declaration (made in India, by the maker). Nothing goes live: their team finishes it in Add Product (Continue draft) and submits it to QC; when you approve it there it goes on sale with "Handmade by …". Change the seller on the maker's page.</p>
                        <div>
                            <label class="{{ $label }}" for="rv-brand">Brand</label>
                            <select id="rv-brand" wire:model="brandId" class="{{ $input }}" data-test="approve-brand">
                                <option value="">Choose</option>
                                @foreach ($brands as $brand)
                                    <option value="{{ $brand->id }}">{{ $brand->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="space-y-1 text-xs">
                            @if ($s->maker_choice === 'market' && $s->market_price_paise)
                                <label class="flex items-center gap-2"><input type="radio" wire:model="sellAt" value="market" /> At the market price {{ $rupees($s->market_price_paise) }} (the maker accepted)</label>
                            @endif
                            <label class="flex items-center gap-2"><input type="radio" wire:model="sellAt" value="own" /> At the maker's own price {{ $rupees($askedPrice) }} (they get {{ $rupees($s->asked_payout_paise) }})</label>
                        </div>
                        <button type="button" wire:click="approve" wire:confirm="Send it to the seller as a draft?" class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-700" data-test="approve-submission">Send to {{ $makerSeller?->store_name ?? 'seller' }}'s products</button>
                    </div>
                @endif

                <div class="{{ $card }} space-y-3">
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Send back</h2>
                    <textarea rows="3" wire:model="note" class="{{ $input }}" placeholder="What to change (better photos, size…), or why it can't be taken. The maker sees this." data-test="review-note"></textarea>
                    <div class="flex gap-2">
                        <button type="button" wire:click="requestChanges" class="rounded-lg border border-amber-400 px-3 py-1.5 text-xs font-bold text-amber-800 dark:text-amber-300" data-test="request-changes">Ask for changes</button>
                        <button type="button" wire:click="reject" wire:confirm="Not accept this product?" class="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold text-red-700 dark:text-red-400" data-test="reject-submission">Not accept</button>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>

<?php

namespace App\Livewire\Admin;

use App\Makers\MakerSubmissionService;
use App\Makers\Models\MakerPayoutChange;
use App\Makers\Models\MakerSubmission;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Makers' own products to review, and payout changes waiting for the owner (docs/prompts/artisan-makers.md, A4b).
 */
new #[Layout('layouts.admin')] class extends Component {
    #[Url]
    public string $status = 'to_review';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
    }

    public function decide(int $changeId, bool $approve, MakerSubmissionService $submissions): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $change = MakerPayoutChange::findOrFail($changeId);
        try {
            $submissions->decide($change, (int) auth('admin')->id(), $approve);
            AdminActivityLogger::log($approve ? 'makers.payout_change_approved' : 'makers.payout_change_declined', $change->maker, ['maker_listing_id' => $change->maker_listing_id, 'new_payout_paise' => $change->new_payout_paise]);
            session()->flash('products_status', $approve ? 'Approved: the new price is on sale.' : 'Declined.');
        } catch (\DomainException $e) {
            session()->flash('products_error', $e->getMessage());
        }
    }
}; ?>

@php
    $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::MAKERS_MANAGE);
    $filters = ['to_review' => 'To review', 'priced' => 'Waiting for the maker', 'draft' => 'Drafts', 'approved' => 'Approved', 'rejected' => 'Not accepted', 'all' => 'All'];
    $query = MakerSubmission::with('maker')->latest('updated_at');
    match ($status) {
        'to_review' => $query->whereIn('status', [MakerSubmission::SUBMITTED, MakerSubmission::ANSWERED]),
        'priced' => $query->whereIn('status', [MakerSubmission::PRICED, MakerSubmission::CHANGES_REQUESTED]),
        'all' => null,
        default => $query->where('status', $status),
    };
    $rows = $query->limit(200)->get();
    $changes = \App\Makers\Models\MakerPayoutChange::with('maker', 'makerListing.listing.variant.product')->where('status', 'waiting')->oldest()->get();
    $rupees = fn (?int $paise) => $paise === null ? '—' : '₹'.number_format($paise / 100, 2);
    $card = 'rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900';
@endphp

<div class="space-y-6" data-test="maker-products-admin">
    <div>
        <a href="{{ route('admin.makers.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Makers</a>
        <h1 class="mt-1 text-xl font-extrabold text-zinc-900 dark:text-white">Makers' products</h1>
        <p class="text-xs text-zinc-500">Products makers added on their own page. Set the market price, ask for changes, or approve: approving makes a product of the house seller.</p>
    </div>

    @if (session('products_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('products_status') }}</p>
    @endif
    @if (session('products_error'))
        <p class="rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300">{{ session('products_error') }}</p>
    @endif

    @if ($changes->isNotEmpty())
        <div class="{{ $card }}" data-test="payout-changes">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Payout changes waiting for you</h2>
            <table class="mt-3 w-full text-xs">
                <thead class="text-left text-zinc-500"><tr><th class="py-1">Maker</th><th>Product</th><th class="text-right">Now</th><th class="text-right">They ask</th><th class="text-right">Customer price would be</th><th></th></tr></thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($changes as $change)
                        <tr>
                            <td class="py-2"><a href="{{ route('admin.makers.show', $change->maker) }}" wire:navigate class="font-semibold text-sky-700 hover:underline dark:text-sky-400">{{ $change->maker->name }}</a></td>
                            <td>{{ $change->makerListing?->listing?->variant?->product?->title }}</td>
                            <td class="text-right">{{ $rupees($change->old_payout_paise) }} <span class="text-zinc-400">({{ $rupees($change->old_price_paise) }})</span></td>
                            <td class="text-right font-bold">{{ $rupees($change->new_payout_paise) }}</td>
                            <td class="text-right">{{ $rupees($change->new_price_paise) }}</td>
                            <td class="text-right">
                                @if ($canManage)
                                    <button type="button" wire:click="decide({{ $change->id }}, true)" class="rounded-lg bg-emerald-600 px-2.5 py-1 font-bold text-white hover:bg-emerald-700" data-test="approve-change-{{ $change->id }}">Approve</button>
                                    <button type="button" wire:click="decide({{ $change->id }}, false)" class="rounded-lg border border-zinc-300 px-2.5 py-1 font-semibold dark:border-zinc-700" data-test="decline-change-{{ $change->id }}">Decline</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="{{ $card }}">
        <div class="flex flex-wrap gap-2">
            @foreach ($filters as $key => $name)
                <a href="{{ route('admin.makers.products.index', ['status' => $key]) }}" wire:navigate class="rounded-full px-3 py-1 text-xs font-semibold {{ $status === $key ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}">{{ $name }}</a>
            @endforeach
        </div>
        <table class="mt-4 w-full text-xs">
            <thead class="text-left text-zinc-500"><tr><th class="py-1">Product</th><th>Maker</th><th>Status</th><th class="text-right">They want</th><th class="text-right">Market price</th><th class="text-right">Updated</th></tr></thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($rows as $row)
                    <tr>
                        <td class="py-2"><a href="{{ route('admin.makers.products.show', $row) }}" wire:navigate class="font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="submission-{{ $row->id }}">{{ $row->title ?: 'Untitled' }}</a></td>
                        <td>{{ $row->maker->name }}</td>
                        <td>{{ MakerSubmission::STATUSES[$row->status] ?? $row->status }}</td>
                        <td class="text-right">{{ $rupees($row->asked_payout_paise) }}</td>
                        <td class="text-right">{{ $rupees($row->market_price_paise) }}</td>
                        <td class="text-right text-zinc-500">@date($row->updated_at)</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-6 text-center text-zinc-500">Nothing here.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

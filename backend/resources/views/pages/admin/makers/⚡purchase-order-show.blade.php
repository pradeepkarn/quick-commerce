<?php

namespace App\Livewire\Admin;

use App\Makers\MakerPurchaseService;
use App\Makers\Models\MakerLedgerEntry;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerPurchaseOrderLine;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One maker purchase order (docs/prompts/artisan-makers.md, A3): move it on, QC, the purchase voucher, and pieces the
 * customer returned going back to the maker.
 */
new #[Layout('layouts.admin')] #[Title('Maker purchase order')] class extends Component {
    #[Locked]
    public int $poId;

    public string $qcNote = '';

    /** @var array<int, string> line id => pieces being returned */
    public array $returnQty = [];

    public function mount(MakerPurchaseOrder $purchaseOrder): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
        $this->poId = $purchaseOrder->id;
    }

    public function po(): MakerPurchaseOrder
    {
        return MakerPurchaseOrder::with('maker', 'lines')->findOrFail($this->poId);
    }

    public function move(string $status, MakerPurchaseService $purchases): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        try {
            $purchases->moveTo($this->po(), $status, trim($this->qcNote) ?: null);
            AdminActivityLogger::log('makers.purchase_order_'.$status, null, ['purchase_order' => $this->po()->number]);
            $this->qcNote = '';
            session()->flash('po_status', 'Now: '.(MakerPurchaseOrder::STATUSES[$status] ?? $status).'.');
        } catch (\DomainException $e) {
            session()->flash('po_error', $e->getMessage());
        }
    }

    public function recordReturn(int $lineId, MakerPurchaseService $purchases): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $line = MakerPurchaseOrderLine::where('purchase_order_id', $this->poId)->findOrFail($lineId);
        try {
            $entry = $purchases->recordReturn($line, (int) ($this->returnQty[$lineId] ?? 0), (int) auth('admin')->id());
            AdminActivityLogger::log('makers.purchase_return', null, ['purchase_order' => $this->po()->number, 'debit_note' => $entry->document_number]);
            unset($this->returnQty[$lineId]);
            session()->flash('po_status', "Debit note {$entry->document_number} recorded.");
        } catch (\DomainException $e) {
            $this->addError('returnQty.'.$lineId, $e->getMessage());
        }
    }
}; ?>

@php
    $po = $this->po();
    $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::MAKERS_MANAGE);
    $rupees = fn (int $paise) => '₹'.number_format($paise / 100, 2);
    $order = $po->order();
    $card = 'rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900';
    $btn = 'rounded-lg px-3 py-1.5 text-xs font-bold';
    $returns = \App\Makers\Models\MakerLedgerEntry::where('purchase_order_id', $po->id)->where('type', \App\Makers\Models\MakerLedgerEntry::PURCHASE_RETURN)->get();
@endphp

<div class="space-y-6" data-test="maker-po">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <a href="{{ route('admin.makers.purchase-orders.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Purchase orders</a>
            <h1 class="mt-1 font-mono text-xl font-extrabold text-zinc-900 dark:text-white">{{ $po->number }}</h1>
            <p class="text-xs text-zinc-500">
                <a href="{{ route('admin.makers.show', $po->maker) }}" wire:navigate class="font-semibold hover:underline">{{ $po->maker->name }}</a> · {{ $po->maker->mobile }}
                · {{ $order ? 'for order '.$order->order_number : 'for stock' }} · raised @date($po->created_at)
            </p>
        </div>
        <span class="rounded-lg bg-zinc-100 px-3 py-1.5 text-xs font-bold dark:bg-zinc-800" data-test="po-status">{{ \App\Makers\Models\MakerPurchaseOrder::STATUSES[$po->status] ?? $po->status }}</span>
    </div>

    @if (session('po_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('po_status') }}</p>
    @endif
    @if (session('po_error'))
        <p class="rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300">{{ session('po_error') }}</p>
    @endif

    <div class="{{ $card }}">
        <table class="w-full text-xs">
            <thead class="text-left text-zinc-500"><tr><th class="pb-2">Piece</th><th class="pb-2 text-right">Qty</th><th class="pb-2 text-right">We buy at</th><th class="pb-2 text-right">Amount</th><th class="pb-2 text-right">Returned</th></tr></thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($po->lines as $line)
                    <tr wire:key="line-{{ $line->id }}">
                        <td class="py-2">{{ $line->title }}</td>
                        <td class="py-2 text-right">{{ $line->qty }}</td>
                        <td class="py-2 text-right">{{ $rupees($line->unit_payout_paise) }}</td>
                        <td class="py-2 text-right">{{ $rupees($line->totalPaise()) }}</td>
                        <td class="py-2 text-right">
                            {{ $line->returned_qty }}
                            @if ($canManage && $po->status === 'qc_passed' && $line->returned_qty < $line->qty)
                                <div class="mt-1 flex justify-end gap-1">
                                    <input type="number" min="1" max="{{ $line->qty - $line->returned_qty }}" wire:model="returnQty.{{ $line->id }}" class="w-16 rounded border border-zinc-300 px-1 py-0.5 text-xs dark:border-zinc-700 dark:bg-zinc-800" />
                                    <button type="button" wire:click="recordReturn({{ $line->id }})" wire:confirm="Record these pieces as returned to the maker? A debit note is made and taken off what we owe them." class="rounded border border-zinc-300 px-2 py-0.5 text-xs font-semibold dark:border-zinc-700" data-test="record-return">Return to maker</button>
                                </div>
                                @error('returnQty.'.$line->id) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr class="font-bold"><td colspan="3" class="pt-2 text-right">Total</td><td class="pt-2 text-right">{{ $rupees($po->total_paise) }}</td><td></td></tr></tfoot>
        </table>
    </div>

    <div class="grid gap-6 md:grid-cols-2">
        <div class="{{ $card }} space-y-3">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Progress</h2>
            <ul class="space-y-1 text-xs text-zinc-600 dark:text-zinc-400">
                <li>Raised: @datetime($po->created_at)</li>
                @if ($po->dispatched_at)<li>Sent{{ $po->updated_by === 'maker' ? ' (marked by the maker)' : '' }}: @datetime($po->dispatched_at){{ $po->courier_name ? ' · '.$po->courier_name : '' }}{{ $po->tracking_number ? ', tracking '.$po->tracking_number : '' }}</li>@endif
                @if ($po->received_at)<li>Received in Faridabad: @datetime($po->received_at) · payment due by {{ $po->received_at->copy()->addDays(\App\Makers\Models\MakerLedgerEntry::CAP_DAYS)->format('d M Y') }} at the latest</li>@endif
                @if ($po->qc_at)<li>QC: @datetime($po->qc_at){{ $po->qc_note ? ' · '.$po->qc_note : '' }}</li>@endif
                @if ($po->cancelled_at)<li>Cancelled: @datetime($po->cancelled_at){{ $po->qc_note ? ' · '.$po->qc_note : '' }}</li>@endif
            </ul>
            @if ($po->voucher_number && $canManage)
                <a href="{{ route('admin.makers.voucher', $po) }}" target="_blank" class="inline-block text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="voucher-link">Purchase voucher {{ $po->voucher_number }}</a>
            @endif
            @foreach ($returns as $return)
                <a href="{{ route('admin.makers.debit-note', $return) }}" target="_blank" class="block text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">Debit note {{ $return->document_number }} ({{ $rupees(abs($return->amount_paise)) }})</a>
            @endforeach
        </div>

        @if ($canManage && isset(\App\Makers\Models\MakerPurchaseOrder::NEXT[$po->status]))
            <div class="{{ $card }} space-y-3" data-test="po-actions">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Next step</h2>
                @if ($po->status === 'received')
                    <textarea wire:model="qcNote" rows="2" placeholder="QC note (required if it fails: what was wrong)" class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                @endif
                <div class="flex flex-wrap gap-2">
                    @foreach (\App\Makers\Models\MakerPurchaseOrder::NEXT[$po->status] as $next)
                        <button type="button" wire:click="move('{{ $next }}')" @if (in_array($next, ['cancelled', 'qc_failed'], true)) wire:confirm="Are you sure?" @endif
                                class="{{ $btn }} {{ match ($next) { 'qc_passed' => 'bg-emerald-600 text-white', 'qc_failed', 'cancelled' => 'border border-red-300 text-red-600', default => 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' } }}" data-test="po-move-{{ $next }}">
                            {{ match ($next) { 'in_production' => 'Maker is making it', 'dispatched' => 'Maker sent it', 'received' => 'Received in Faridabad', 'qc_passed' => 'QC passed: buy it', 'qc_failed' => 'QC failed', 'cancelled' => 'Cancel', default => $next } }}
                        </button>
                    @endforeach
                </div>
                @if ($po->status === 'received')
                    <p class="text-xs text-zinc-500">QC passed makes the purchase voucher and holds the payment until the customer's return window closes (never more than 44 days after receipt).</p>
                @endif
            </div>
        @endif
    </div>
</div>

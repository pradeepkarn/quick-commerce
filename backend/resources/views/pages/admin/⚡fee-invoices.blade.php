<?php

namespace App\Livewire\Admin;

use App\Settlements\Models\SellerFeeInvoice;
use App\Support\AdminPermissions;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/*
 * Khilauna's monthly fee invoices to sellers (docs/prompts/fee-invoices.md). Issued on the 1st by
 * settlements:fee-invoices; this page lists them.
 */
new #[Layout('layouts.admin')] #[Title('Fee Invoices')] class extends Component {
    use WithPagination;

    public string $period = '';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::SETTLEMENTS_VIEW);
    }

    #[Computed]
    public function invoices(): LengthAwarePaginator
    {
        return SellerFeeInvoice::query()
            ->when($this->period !== '', fn ($q) => $q->where('period', $this->period))
            ->orderByDesc('invoice_date')->orderByDesc('id')
            ->paginate(30);
    }
}; ?>

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
@endphp
<div class="space-y-4">
    <div>
        <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Fee Invoices</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ brand_name() }}'s GST tax invoices to sellers for each month's fees (commission, closing, payment collection and shipping), issued on the 1st for the month before. Sellers see theirs under Payments.</p>
    </div>
    <div class="flex items-center gap-2">
        <label for="period" class="text-xs font-semibold text-zinc-600 dark:text-zinc-300">Month</label>
        <input id="period" type="month" wire:model.live="period" class="rounded-lg border border-zinc-300 px-2 py-1 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
    </div>
    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <table class="w-full text-left text-sm" data-test="fee-invoices-table">
            <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50">
                <tr><th class="px-4 py-2">Invoice</th><th class="px-4 py-2">Month</th><th class="px-4 py-2">Seller</th><th class="px-4 py-2 text-right">Taxable</th><th class="px-4 py-2 text-right">GST</th><th class="px-4 py-2 text-right">Total</th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->invoices as $invoice)
                    <tr>
                        <td class="px-4 py-2 font-mono"><a href="{{ route('admin.fee-invoices.show', $invoice) }}" target="_blank" class="text-sky-700 hover:underline dark:text-sky-400">{{ $invoice->invoice_number }}</a></td>
                        <td class="px-4 py-2">{{ $invoice->period }}</td>
                        <td class="px-4 py-2">{{ $invoice->recipient['legal_name'] ?? '' }}</td>
                        <td class="px-4 py-2 text-right">{{ $money($invoice->taxable_paise) }}</td>
                        <td class="px-4 py-2 text-right">{{ $money($invoice->gst_paise) }}</td>
                        <td class="px-4 py-2 text-right font-semibold">{{ $money($invoice->total_paise) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-6 text-center text-zinc-500">No fee invoices yet. They are issued on the 1st of each month.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $this->invoices->links() }}
</div>

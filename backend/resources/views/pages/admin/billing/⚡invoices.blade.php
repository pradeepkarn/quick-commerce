<?php

use App\Billing\Models\SubscriptionInvoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Plan Invoices')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** @return LengthAwarePaginator<int, SubscriptionInvoice> */
    #[Computed]
    public function invoices(): LengthAwarePaginator
    {
        $q = trim($this->search);

        return SubscriptionInvoice::query()
            ->when($q !== '', fn (Builder $b) => $b->where(fn (Builder $w) => $w->where('number', 'like', "%{$q}%")
                ->orWhere('recipient->legal_name', 'like', "%{$q}%")->orWhere('razorpay_payment_id', 'like', "%{$q}%")))
            ->latest('issued_at')
            ->paginate(25);
    }

    /** @return array{count: int, total: int} this financial year's plan income, GST included */
    #[Computed]
    public function yearTotals(): array
    {
        $start = now('Asia/Kolkata')->month >= 4 ? now('Asia/Kolkata')->startOfYear()->addMonths(3) : now('Asia/Kolkata')->subYear()->startOfYear()->addMonths(3);
        $rows = SubscriptionInvoice::query()->where('issued_at', '>=', $start->utc());

        return ['count' => (clone $rows)->count(), 'total' => (int) $rows->sum('total_paise')];
    }
}; ?>

<div class="max-w-5xl space-y-6">
    @include('partials.admin-billing-nav')

    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">Plan invoices</h1>
            <p class="text-sm text-zinc-500">GST invoices for merchants' plan payments. This financial year: {{ $this->yearTotals['count'] }} invoices, ₹{{ number_format($this->yearTotals['total'] / 100, 2) }} with GST.</p>
        </div>
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Invoice no., merchant or payment id" class="h-10 w-72 rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900">
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
        <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
            <thead class="bg-zinc-50 text-left text-xs uppercase text-zinc-500 dark:bg-zinc-800/60">
                <tr>
                    <th class="px-4 py-3">Invoice</th>
                    <th class="px-4 py-3">Merchant</th>
                    <th class="px-4 py-3">Plan</th>
                    <th class="px-4 py-3 text-right">Taxable</th>
                    <th class="px-4 py-3 text-right">GST</th>
                    <th class="px-4 py-3 text-right">Total</th>
                    <th class="px-4 py-3">Paid by</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($this->invoices as $invoice)
                    <tr wire:key="inv-{{ $invoice->id }}">
                        <td class="px-4 py-3"><a href="{{ route('admin.billing.invoices.show', $invoice->id) }}" class="font-mono underline" target="_blank">{{ $invoice->number }}</a>
                            <span class="block text-xs text-zinc-500">{{ $invoice->issued_at->timezone('Asia/Kolkata')->format('j M Y') }}</span></td>
                        <td class="px-4 py-3"><a href="{{ route('admin.billing.subscriptions.show', $invoice->merchant_id) }}" wire:navigate class="underline">{{ $invoice->recipient['legal_name'] ?? '—' }}</a></td>
                        <td class="px-4 py-3">{{ $invoice->plan_name }}</td>
                        <td class="px-4 py-3 text-right">₹{{ number_format($invoice->taxable_paise / 100, 2) }}</td>
                        <td class="px-4 py-3 text-right">₹{{ number_format($invoice->gstPaise() / 100, 2) }}</td>
                        <td class="px-4 py-3 text-right font-semibold">₹{{ number_format($invoice->total_paise / 100, 2) }}</td>
                        <td class="px-4 py-3 text-xs">{{ $invoice->razorpay_payment_id ? 'Razorpay' : 'Manual'.($invoice->manual_reference ? ': '.$invoice->manual_reference : '') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-6 text-center text-zinc-500">No invoices yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->invoices->links() }}
</div>

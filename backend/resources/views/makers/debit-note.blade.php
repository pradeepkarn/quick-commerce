@extends('makers.document', [
    'title' => 'Debit note '.$entry->document_number,
    'backUrl' => $backUrl ?? route('admin.makers.show', $entry->maker),
    'maker' => $entry->maker,
])

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
    $qty = $entry->line && $entry->line->unit_payout_paise > 0 ? intdiv(abs($entry->amount_paise), $entry->line->unit_payout_paise) : null;
@endphp

@section('header')
    <header class="flex flex-col gap-4 border-b border-zinc-200 pb-5 sm:flex-row sm:justify-between">
        <div>
            <h1 class="text-xl font-black tracking-tight">Debit Note</h1>
            <p class="mt-0.5 text-xs text-zinc-500">Purchase return to a supplier not registered under GST</p>
        </div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
            <dt class="text-zinc-500">Debit note no.</dt><dd class="font-mono font-bold" data-test="debit-note-number">{{ $entry->document_number }}</dd>
            <dt class="text-zinc-500">Date</dt><dd>{{ $entry->created_at?->format('d M Y') }}</dd>
            @if ($entry->purchaseOrder?->voucher_number)
                <dt class="text-zinc-500">Against voucher</dt><dd class="font-mono">{{ $entry->purchaseOrder->voucher_number }}</dd>
            @endif
        </dl>
    </header>
@endsection

@section('body')
    <div class="overflow-x-auto py-5">
        <table class="w-full min-w-[28rem] text-xs">
            <thead>
                <tr class="border-b border-zinc-200 text-left text-[11px] uppercase tracking-wider text-zinc-500">
                    <th class="py-2 pr-2 font-bold">Item returned</th>
                    <th class="py-2 pr-2 text-right font-bold">Qty</th>
                    <th class="py-2 pr-2 text-right font-bold">Rate</th>
                    <th class="py-2 text-right font-bold">Amount</th>
                </tr>
            </thead>
            <tbody>
                <tr class="border-b border-zinc-100">
                    <td class="py-2 pr-2">{{ $entry->line?->title }}</td>
                    <td class="py-2 pr-2 text-right">{{ $qty ?? '—' }}</td>
                    <td class="py-2 pr-2 text-right">{{ $entry->line ? $money($entry->line->unit_payout_paise) : '—' }}</td>
                    <td class="py-2 text-right" data-test="debit-note-total">{{ $money(abs($entry->amount_paise)) }}</td>
                </tr>
            </tbody>
        </table>
        <p class="mt-3 text-xs text-zinc-600">{{ $entry->note }}</p>
    </div>
@endsection

@section('footer')
    This amount is taken off what {{ $buyer['name'] }} owes the supplier. The goods are sent back to the supplier.
@endsection

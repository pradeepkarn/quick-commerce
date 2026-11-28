@extends('makers.document', [
    'title' => 'Purchase voucher '.$po->voucher_number,
    'backUrl' => $backUrl ?? route('admin.makers.purchase-orders.show', $po),
    'maker' => $po->maker,
])

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
@endphp

@section('header')
    <header class="flex flex-col gap-4 border-b border-zinc-200 pb-5 sm:flex-row sm:justify-between">
        <div>
            <h1 class="text-xl font-black tracking-tight">Purchase Voucher</h1>
            <p class="mt-0.5 text-xs text-zinc-500">Purchase from a supplier not registered under GST</p>
        </div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
            <dt class="text-zinc-500">Voucher no.</dt><dd class="font-mono font-bold" data-test="voucher-number">{{ $po->voucher_number }}</dd>
            <dt class="text-zinc-500">Date</dt><dd>{{ $po->qc_at?->format('d M Y') }}</dd>
            <dt class="text-zinc-500">Purchase order</dt><dd class="font-mono">{{ $po->number }}</dd>
            <dt class="text-zinc-500">Goods received</dt><dd>{{ $po->received_at?->format('d M Y') }}</dd>
        </dl>
    </header>
@endsection

@section('body')
    <div class="overflow-x-auto py-5">
        <table class="w-full min-w-[32rem] text-xs">
            <thead>
                <tr class="border-b border-zinc-200 text-left text-[11px] uppercase tracking-wider text-zinc-500">
                    <th class="py-2 pr-2 font-bold">Item</th>
                    <th class="py-2 pr-2 font-bold">HSN</th>
                    <th class="py-2 pr-2 text-right font-bold">Qty</th>
                    <th class="py-2 pr-2 text-right font-bold">Rate</th>
                    <th class="py-2 text-right font-bold">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($po->lines as $line)
                    <tr class="border-b border-zinc-100">
                        <td class="py-2 pr-2">{{ $line->title }}</td>
                        <td class="py-2 pr-2 font-mono">{{ $hsn[$line->listing_id] ?? '' }}</td>
                        <td class="py-2 pr-2 text-right">{{ $line->qty }}</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line->unit_payout_paise) }}</td>
                        <td class="py-2 text-right">{{ $money($line->totalPaise()) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="font-bold"><td colspan="4" class="py-2 pr-2 text-right">Total (no GST)</td><td class="py-2 text-right" data-test="voucher-total">{{ $money($po->total_paise) }}</td></tr>
            </tfoot>
        </table>
    </div>
@endsection

@section('footer')
    Payment by UPI or bank transfer to the supplier's own account, after the customer's return window closes and within
    45 days of receiving the goods.
@endsection

@extends('orders.document', ['title' => 'Credit note '.$note->credit_note_number])

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
    $tax = $note->taxSplit();
@endphp

@section('header')
    <header class="flex flex-col gap-4 border-b border-zinc-200 pb-5 sm:flex-row sm:justify-between">
        <div>
            <h1 class="text-xl font-black tracking-tight">Credit Note</h1>
            <p class="mt-0.5 text-xs text-zinc-500">Issued under section 34 of the CGST Act, 2017</p>
        </div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
            <dt class="text-zinc-500">Credit note no.</dt><dd class="font-mono font-bold" data-test="credit-note-number">{{ $note->credit_note_number }}</dd>
            <dt class="text-zinc-500">Date</dt><dd>{{ $note->credit_note_date->format('d M Y') }}</dd>
            <dt class="text-zinc-500">Against invoice</dt><dd class="font-mono">{{ $note->invoice_number }}</dd>
            <dt class="text-zinc-500">Invoice date</dt><dd>{{ $note->invoice_date?->format('d M Y') ?? '—' }}</dd>
            <dt class="text-zinc-500">Order</dt><dd class="font-mono">{{ $sellerOrder->order->order_number }}</dd>
            <dt class="text-zinc-500">Reason</dt><dd>{{ $note->reason->label() }}</dd>
        </dl>
    </header>
@endsection

@section('body')
    <div class="overflow-x-auto py-5">
        <table class="w-full min-w-[34rem] text-xs">
            <thead>
                <tr class="border-b border-zinc-200 text-left text-[11px] uppercase tracking-wider text-zinc-500">
                    <th class="py-2 pr-2 font-bold">Item</th>
                    <th class="py-2 pr-2 font-bold">HSN</th>
                    <th class="py-2 pr-2 text-right font-bold">Units</th>
                    <th class="py-2 pr-2 text-right font-bold">Taxable value</th>
                    <th class="py-2 pr-2 text-right font-bold">GST rate</th>
                    <th class="py-2 pr-2 text-right font-bold">GST</th>
                    <th class="py-2 text-right font-bold">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($note->items as $line)
                    <tr class="border-b border-zinc-100 align-top">
                        <td class="py-2 pr-2">
                            @if ($line->orderItem)
                                <span class="font-semibold">{{ $line->orderItem->title }}</span>
                                @if ($line->orderItem->variant_title)<span class="block text-zinc-500">{{ $line->orderItem->variant_title }}</span>@endif
                                <span class="block font-mono text-[10px] text-zinc-400">{{ $line->orderItem->sku }}</span>
                            @else
                                <span class="font-semibold" data-test="credit-note-delivery">Delivery charges</span>
                            @endif
                        </td>
                        <td class="py-2 pr-2 font-mono">{{ $line->hsn_code ?? '—' }}</td>
                        <td class="py-2 pr-2 text-right">{{ $line->units }}</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line->taxable_paise) }}</td>
                        <td class="py-2 pr-2 text-right">{{ rtrim(rtrim(number_format($line->gst_rate, 2), '0'), '.') }}%</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line->gst_paise) }}</td>
                        <td class="py-2 text-right font-semibold">{{ $money($line->total_paise) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <dl class="ml-auto grid max-w-xs grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-xs">
        <dt class="text-zinc-500">Taxable value</dt><dd class="text-right">{{ $money($note->taxable_paise) }}</dd>
        @if ($note->is_inter_state)
            <dt class="text-zinc-500">IGST</dt><dd class="text-right">{{ $money($tax['igst']) }}</dd>
        @else
            <dt class="text-zinc-500">CGST</dt><dd class="text-right">{{ $money($tax['cgst']) }}</dd>
            <dt class="text-zinc-500">SGST / UTGST</dt><dd class="text-right">{{ $money($tax['sgst']) }}</dd>
        @endif
        <dt class="border-t border-zinc-200 pt-1 font-bold">Total credit</dt><dd class="border-t border-zinc-200 pt-1 text-right font-bold" data-test="credit-note-total">{{ $money($note->total_paise) }}</dd>
    </dl>
@endsection

@section('footer')
    This credit note reduces the value and tax of the invoice above for the units listed.
@endsection

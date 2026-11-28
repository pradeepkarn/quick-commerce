@extends('orders.document', ['title' => 'Tax invoice '.$sellerOrder->invoice_number])

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
@endphp

@section('header')
    <header class="flex flex-col gap-4 border-b border-zinc-200 pb-5 sm:flex-row sm:justify-between">
        <div>
            <h1 class="text-xl font-black tracking-tight">Tax Invoice</h1>
            <p class="mt-0.5 text-xs text-zinc-500">Issued under section 31 of the CGST Act, 2017</p>
        </div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
            <dt class="text-zinc-500">Invoice no.</dt><dd class="font-mono font-bold" data-test="invoice-number">{{ $sellerOrder->invoice_number }}</dd>
            <dt class="text-zinc-500">Invoice date</dt><dd>{{ $sellerOrder->invoice_date?->format('d M Y') ?? '—' }}</dd>
            <dt class="text-zinc-500">Order</dt><dd class="font-mono">{{ $sellerOrder->order->order_number }}</dd>
            <dt class="text-zinc-500">Order date</dt><dd>{{ format_date($sellerOrder->placed_at) }}</dd>
            <dt class="text-zinc-500">Payment</dt><dd>{{ $sellerOrder->order->payment_method->label() }}</dd>
        </dl>
    </header>
@endsection

@section('body')
    <div class="overflow-x-auto py-5">
        <table class="w-full min-w-[36rem] text-xs">
            <thead>
                <tr class="border-b border-zinc-200 text-left text-[11px] uppercase tracking-wider text-zinc-500">
                    <th class="py-2 pr-2 font-bold">Item</th>
                    <th class="py-2 pr-2 font-bold">HSN</th>
                    <th class="py-2 pr-2 text-right font-bold">Qty</th>
                    <th class="py-2 pr-2 text-right font-bold">Taxable value</th>
                    <th class="py-2 pr-2 text-right font-bold">GST rate</th>
                    <th class="py-2 pr-2 text-right font-bold">GST</th>
                    <th class="py-2 text-right font-bold">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="border-b border-zinc-100 align-top">
                        <td class="py-2 pr-2">
                            <span class="font-semibold">{{ $line['item']->title }}</span>
                            @if ($line['item']->variant_title)<span class="block text-zinc-500">{{ $line['item']->variant_title }}</span>@endif
                            <span class="block font-mono text-[10px] text-zinc-400">{{ $line['item']->sku }}</span>
                            @if ($line['seller_discount'] > 0)
                                <span class="block text-[10px] text-emerald-700">Includes a discount of {{ $money($line['seller_discount']) }}</span>
                            @endif
                        </td>
                        <td class="py-2 pr-2 font-mono">{{ $line['item']->hsn_code ?? '—' }}</td>
                        <td class="py-2 pr-2 text-right">{{ $line['item']->qty }}</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line['taxable']) }}</td>
                        <td class="py-2 pr-2 text-right">{{ rtrim(rtrim(number_format((float) $line['item']->gst_rate, 2), '0'), '.') }}%</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line['gst']) }}</td>
                        <td class="py-2 text-right font-semibold">{{ $money($line['total']) }}</td>
                    </tr>
                @endforeach
                @if ($delivery)
                    <tr class="border-b border-zinc-100 align-top" data-test="invoice-delivery">
                        <td class="py-2 pr-2"><span class="font-semibold">Delivery charges</span></td>
                        <td class="py-2 pr-2 font-mono">{{ $delivery['hsn'] ?? '—' }}</td>
                        <td class="py-2 pr-2 text-right">—</td>
                        <td class="py-2 pr-2 text-right">{{ $money($delivery['taxable']) }}</td>
                        <td class="py-2 pr-2 text-right">{{ rtrim(rtrim(number_format((float) $delivery['rate'], 2), '0'), '.') }}%</td>
                        <td class="py-2 pr-2 text-right">{{ $money($delivery['gst']) }}</td>
                        <td class="py-2 text-right font-semibold">{{ $money($delivery['total']) }}</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <dl class="ml-auto grid max-w-xs grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-xs">
        <dt class="text-zinc-500">Taxable value</dt><dd class="text-right">{{ $money($totals['taxable']) }}</dd>
        @if ($interState)
            <dt class="text-zinc-500">IGST</dt><dd class="text-right">{{ $money($totals['gst']) }}</dd>
        @else
            <dt class="text-zinc-500">CGST</dt><dd class="text-right">{{ $money(intdiv($totals['gst'], 2)) }}</dd>
            <dt class="text-zinc-500">SGST / UTGST</dt><dd class="text-right">{{ $money($totals['gst'] - intdiv($totals['gst'], 2)) }}</dd>
        @endif
        <dt class="border-t border-zinc-200 pt-1 font-bold">Invoice total</dt><dd class="border-t border-zinc-200 pt-1 text-right font-bold" data-test="invoice-total">{{ $money($totals['total']) }}</dd>
        @if ($totals['platform_discount'] > 0)
            <dt class="text-zinc-500">Coupon paid by {{ brand_name() }}</dt><dd class="text-right">−{{ $money($totals['platform_discount']) }}</dd>
            <dt class="font-semibold">Paid by customer</dt><dd class="text-right font-semibold">{{ $money($totals['total'] - $totals['platform_discount']) }}</dd>
        @endif
    </dl>

    @if ($creditNotes->isNotEmpty())
        <p class="mt-6 text-xs text-zinc-600">
            Credit notes against this invoice:
            @foreach ($creditNotes as $note)
                <span class="font-mono">{{ $note->credit_note_number }}</span> ({{ $money($note->total_paise) }})@if (! $loop->last), @endif
            @endforeach
        </p>
    @endif
@endsection

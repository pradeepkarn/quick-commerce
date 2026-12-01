{{-- A GST tax invoice for an app order, as issued (App\Orders\Services\AppOrderInvoiceService). Opened from the app
     through a signed link. Expects $invoice (CustomerOrderInvoice) and $order (CustomerOrder). --}}
@extends('orders.document', [
    'title' => 'Tax invoice '.$invoice->invoice_number,
    'backUrl' => route('home'),
    'supplier' => $invoice->supplier,
    'recipient' => $invoice->recipient,
])

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
    $rate = fn (float $value) => rtrim(rtrim(number_format($value, 2), '0'), '.').'%';
@endphp

@section('header')
    <header class="flex flex-col gap-4 border-b border-zinc-200 pb-5 sm:flex-row sm:justify-between">
        <div>
            <h1 class="text-xl font-black tracking-tight">Tax Invoice</h1>
            <p class="mt-0.5 text-xs text-zinc-500">Issued under section 31 of the CGST Act, 2017</p>
            <p class="mt-1 text-xs text-zinc-500">{{ $invoice->kind === \App\Models\CustomerOrderInvoice::KIND_GOODS ? 'Goods supplied by the seller' : 'Delivery and service charges' }}</p>
        </div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
            <dt class="text-zinc-500">Invoice no.</dt><dd class="font-mono font-bold" data-test="invoice-number">{{ $invoice->invoice_number }}</dd>
            <dt class="text-zinc-500">Invoice date</dt><dd>{{ $invoice->invoice_date->format('d M Y') }}</dd>
            <dt class="text-zinc-500">Order</dt><dd class="font-mono">{{ $order->order_number }}</dd>
            <dt class="text-zinc-500">Payment</dt><dd>{{ $order->payment_method === 'cod' ? 'Cash on delivery' : 'Paid online' }}</dd>
        </dl>
    </header>
@endsection

@section('body')
    <div class="overflow-x-auto py-5">
        <table class="w-full min-w-[36rem] text-xs">
            <thead>
                <tr class="border-b border-zinc-200 text-left text-[11px] uppercase tracking-wider text-zinc-500">
                    <th class="py-2 pr-2 font-bold">Description</th>
                    <th class="py-2 pr-2 font-bold">{{ $invoice->kind === \App\Models\CustomerOrderInvoice::KIND_GOODS ? 'HSN' : 'SAC' }}</th>
                    <th class="py-2 pr-2 text-right font-bold">Qty</th>
                    <th class="py-2 pr-2 text-right font-bold">Taxable value</th>
                    <th class="py-2 pr-2 text-right font-bold">GST rate</th>
                    <th class="py-2 pr-2 text-right font-bold">GST</th>
                    <th class="py-2 text-right font-bold">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->lines as $line)
                    <tr class="border-b border-zinc-100 align-top" data-test="invoice-line">
                        <td class="py-2 pr-2">
                            <span class="font-semibold">{{ $line['description'] }}</span>
                            @if ($line['detail'])<span class="block text-zinc-500">{{ $line['detail'] }}</span>@endif
                        </td>
                        <td class="py-2 pr-2 font-mono">{{ $line['code'] ?? '—' }}</td>
                        <td class="py-2 pr-2 text-right">{{ $line['qty'] ?? '—' }}</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line['taxable']) }}</td>
                        <td class="py-2 pr-2 text-right">{{ $rate((float) $line['rate']) }}</td>
                        <td class="py-2 pr-2 text-right">{{ $money($line['gst']) }}</td>
                        <td class="py-2 text-right font-semibold">{{ $money($line['total']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <dl class="ml-auto grid max-w-xs grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-xs">
        <dt class="text-zinc-500">Taxable value</dt><dd class="text-right">{{ $money($invoice->taxable_total) }}</dd>
        @if ($invoice->inter_state)
            <dt class="text-zinc-500">IGST</dt><dd class="text-right" data-test="invoice-igst">{{ $money($invoice->gst_total) }}</dd>
        @else
            <dt class="text-zinc-500">CGST</dt><dd class="text-right" data-test="invoice-cgst">{{ $money(intdiv($invoice->gst_total, 2)) }}</dd>
            <dt class="text-zinc-500">SGST / UTGST</dt><dd class="text-right">{{ $money($invoice->gst_total - intdiv($invoice->gst_total, 2)) }}</dd>
        @endif
        <dt class="border-t border-zinc-200 pt-1 font-bold">Invoice total</dt><dd class="border-t border-zinc-200 pt-1 text-right font-bold" data-test="invoice-total">{{ $money($invoice->total) }}</dd>
    </dl>
@endsection

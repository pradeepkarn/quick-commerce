{{-- Khilauna's monthly GST tax invoice to a seller for its fees (docs/prompts/fee-invoices.md) --}}
@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, 2);
    $tax = $invoice->taxSplit();
    $rate = rtrim(rtrim(number_format((float) config('settlements.fee_invoice.gst_rate', 18), 2), '0'), '.');
    $supplier = $invoice->supplier;
    $recipient = $invoice->recipient;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tax invoice {{ $invoice->invoice_number }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-zinc-100 text-zinc-900 antialiased print:bg-white">
    <main class="mx-auto my-6 max-w-3xl bg-white p-6 text-sm shadow-sm sm:p-10 print:my-0 print:max-w-none print:p-0 print:shadow-none">
        <div class="mb-6 flex items-center justify-between gap-3 print:hidden">
            <a href="{{ $backUrl }}" class="text-xs font-semibold text-zinc-500 hover:text-zinc-900">&larr; Back</a>
            <button type="button" onclick="window.print()" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-bold hover:bg-zinc-50">Print or save as PDF</button>
        </div>

        <header class="flex flex-col gap-4 border-b border-zinc-200 pb-5 sm:flex-row sm:justify-between">
            <div>
                <h1 class="text-xl font-black tracking-tight">Tax Invoice</h1>
                <p class="mt-0.5 text-xs text-zinc-500">Marketplace and shipping services for {{ \Carbon\Carbon::createFromFormat('Y-m', $invoice->period)->format('F Y') }}</p>
            </div>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
                <dt class="text-zinc-500">Invoice no.</dt><dd class="font-mono font-bold" data-test="fee-invoice-number">{{ $invoice->invoice_number }}</dd>
                <dt class="text-zinc-500">Date</dt><dd>{{ $invoice->invoice_date->format('d M Y') }}</dd>
                <dt class="text-zinc-500">Period</dt><dd>{{ \Carbon\Carbon::createFromFormat('Y-m', $invoice->period)->format('M Y') }}</dd>
            </dl>
        </header>

        <section class="grid gap-6 border-b border-zinc-200 py-5 sm:grid-cols-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Supplier</h2>
                <p class="mt-1 font-bold">{{ $supplier['legal_name'] }}</p>
                <p class="text-xs text-zinc-600">{{ $supplier['address'] }}</p>
                <p class="text-xs text-zinc-600">State: {{ \App\Support\GstStateCodes::label($supplier['state']) }}</p>
                <p class="mt-1 text-xs">GSTIN: <span class="font-mono" data-test="fee-invoice-supplier-gstin">{{ $supplier['gstin'] }}</span></p>
            </div>
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Bill to</h2>
                <p class="mt-1 font-bold">{{ $recipient['legal_name'] }}</p>
                <p class="text-xs text-zinc-600">{{ $recipient['address'] }}</p>
                <p class="mt-1 text-xs">GSTIN: <span class="font-mono">{{ $recipient['gstin'] ?: 'Unregistered' }}</span></p>
                <p class="mt-1 text-xs">Place of supply: {{ \App\Support\GstStateCodes::label($invoice->place_of_supply) }}</p>
            </div>
        </section>

        <div class="overflow-x-auto py-5">
            <table class="w-full min-w-[30rem] text-xs">
                <thead>
                    <tr class="border-b border-zinc-200 text-left text-[11px] uppercase tracking-wider text-zinc-500">
                        <th class="py-2 pr-2 font-bold">Service</th>
                        <th class="py-2 pr-2 font-bold">SAC</th>
                        <th class="py-2 pr-2 text-right font-bold">Taxable value</th>
                        <th class="py-2 pr-2 text-right font-bold">GST rate</th>
                        <th class="py-2 pr-2 text-right font-bold">GST</th>
                        <th class="py-2 text-right font-bold">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice->lines as $line)
                        <tr class="border-b border-zinc-100 align-top" data-test="fee-invoice-line">
                            <td class="py-2 pr-2 font-semibold">{{ $line['label'] }}</td>
                            <td class="py-2 pr-2 font-mono">{{ $line['sac'] }}</td>
                            <td class="py-2 pr-2 text-right">{{ $money($line['taxable']) }}</td>
                            <td class="py-2 pr-2 text-right">{{ $rate }}%</td>
                            <td class="py-2 pr-2 text-right">{{ $money($line['gst']) }}</td>
                            <td class="py-2 text-right font-semibold">{{ $money($line['taxable'] + $line['gst']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <dl class="ml-auto grid max-w-xs grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-xs">
            <dt class="text-zinc-500">Taxable value</dt><dd class="text-right">{{ $money($invoice->taxable_paise) }}</dd>
            @if ($invoice->is_inter_state)
                <dt class="text-zinc-500">IGST</dt><dd class="text-right">{{ $money($tax['igst']) }}</dd>
            @else
                <dt class="text-zinc-500">CGST</dt><dd class="text-right">{{ $money($tax['cgst']) }}</dd>
                <dt class="text-zinc-500">SGST / UTGST</dt><dd class="text-right">{{ $money($tax['sgst']) }}</dd>
            @endif
            <dt class="border-t border-zinc-200 pt-1 font-bold">Invoice total</dt><dd class="border-t border-zinc-200 pt-1 text-right font-bold" data-test="fee-invoice-total">{{ $money($invoice->total_paise) }}</dd>
        </dl>

        <footer class="mt-8 border-t border-zinc-200 pt-4 text-[11px] leading-relaxed text-zinc-500">
            Fees for the month, net of fees reversed on cancelled and returned orders, already deducted from your payouts.
            You can claim the GST on this invoice as input tax credit. Tax is not payable on reverse charge.
            Computer-generated document.
            <span class="mt-3 block text-right text-xs text-zinc-700">For {{ $supplier['legal_name'] }}<br>Authorised signatory</span>
        </footer>
    </main>
</body>
</html>

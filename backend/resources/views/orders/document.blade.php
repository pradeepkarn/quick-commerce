{{-- Printable GST document shell: tax invoice and credit note. Expects $title, $backUrl, $supplier, $recipient. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-zinc-100 text-zinc-900 antialiased print:bg-white">
    <main class="mx-auto my-6 max-w-3xl bg-white p-6 text-sm shadow-sm sm:p-10 print:my-0 print:max-w-none print:p-0 print:shadow-none">
        <div class="mb-6 flex items-center justify-between gap-3 print:hidden">
            <a href="{{ $backUrl }}" class="text-xs font-semibold text-zinc-500 hover:text-zinc-900">&larr; Back to order</a>
            <button type="button" onclick="window.print()" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-bold hover:bg-zinc-50">Print or save as PDF</button>
        </div>

        @yield('header')

        <section class="grid gap-6 border-b border-zinc-200 py-5 sm:grid-cols-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Supplier</h2>
                <p class="mt-1 font-bold">{{ $supplier['legal_name'] }}</p>
                @if ($supplier['address'] !== '')<p class="text-xs text-zinc-600">{{ $supplier['address'] }}</p>@endif
                @if ($supplier['state'])<p class="text-xs text-zinc-600">State: {{ \App\Support\GstStateCodes::label($supplier['state']) }}</p>@endif
                <p class="mt-1 text-xs">GSTIN: <span class="font-mono" data-test="supplier-gstin">{{ $supplier['gstin'] ?: 'Unregistered' }}</span></p>
            </div>
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Bill to / Ship to</h2>
                <p class="mt-1 font-bold">{{ $recipient['name'] }}</p>
                @foreach ($recipient['lines'] as $line)
                    <p class="text-xs text-zinc-600">{{ $line }}</p>
                @endforeach
                <p class="mt-1 text-xs">Place of supply: {{ \App\Support\GstStateCodes::label($recipient['state']) }}</p>
            </div>
        </section>

        @yield('body')

        <footer class="mt-8 border-t border-zinc-200 pt-4 text-[11px] leading-relaxed text-zinc-500">
            @yield('footer')
            Sold through {{ brand_name() }} (e-commerce operator). Tax is not payable on reverse charge.
            Computer-generated document.
            <span class="mt-3 block text-right text-xs text-zinc-700">For {{ $supplier['legal_name'] }}<br>Authorised signatory</span>
        </footer>
    </main>
</body>
</html>

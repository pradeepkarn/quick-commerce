{{-- Printable maker document shell (docs/prompts/artisan-makers.md, A3). Expects $title, $backUrl, $buyer, $maker. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-zinc-100 text-zinc-900 antialiased print:bg-white">
    <main class="mx-auto my-6 max-w-3xl bg-white p-6 text-sm shadow-sm sm:p-10 print:my-0 print:max-w-none print:p-0 print:shadow-none">
        <div class="mb-6 flex items-center justify-between gap-3 print:hidden">
            <a href="{{ $backUrl }}" class="text-xs font-semibold text-zinc-500 hover:text-zinc-900">&larr; Back</a>
            <button type="button" onclick="window.print()" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-bold hover:bg-zinc-50">Print or save as PDF</button>
        </div>

        @yield('header')

        <section class="grid gap-6 border-b border-zinc-200 py-5 sm:grid-cols-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Supplier (maker)</h2>
                <p class="mt-1 font-bold">{{ $maker->name }}</p>
                @if ($maker->group_name)<p class="text-xs text-zinc-600">{{ $maker->group_name }}</p>@endif
                @if ($maker->address)<p class="text-xs text-zinc-600">{{ $maker->address }}{{ $maker->pincode ? ' '.$maker->pincode : '' }}</p>@endif
                <p class="text-xs text-zinc-600">{{ $maker->district ? $maker->district.', ' : '' }}{{ $maker->state }}</p>
                <p class="mt-1 text-xs">PAN: <span class="font-mono">{{ $maker->pan ?: '—' }}</span>@if ($maker->udyam_number) · Udyam: <span class="font-mono">{{ $maker->udyam_number }}</span>@endif</p>
                <p class="text-xs">GSTIN: Not registered</p>
            </div>
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Buyer</h2>
                <p class="mt-1 font-bold">{{ $buyer['name'] }}</p>
                @if ($buyer['address'] !== '')<p class="text-xs text-zinc-600">{{ $buyer['address'] }}</p>@endif
                @if ($buyer['state'] !== '')<p class="text-xs text-zinc-600">{{ $buyer['state'] }}</p>@endif
                <p class="mt-1 text-xs">GSTIN: <span class="font-mono">{{ $buyer['gstin'] ?: '—' }}</span></p>
            </div>
        </section>

        @yield('body')

        <footer class="mt-8 border-t border-zinc-200 pt-4 text-[11px] leading-relaxed text-zinc-500">
            @yield('footer')
            The supplier is not registered under GST and charged no GST. Tax is not payable on reverse charge.
            Computer-generated document.
            <span class="mt-3 block text-right text-xs text-zinc-700">For {{ $buyer['name'] }}<br>Authorised signatory</span>
        </footer>
    </main>
</body>
</html>

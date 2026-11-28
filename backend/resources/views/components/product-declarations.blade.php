@props([
    'rows' => [],
])

{{-- The Legal Metrology declarations on the product page. They stay visible, not behind a toggle: customers must see them before buying --}}
@if ($rows !== [])
    <section {{ $attributes }} aria-labelledby="declarations-heading" data-test="product-declarations">
        <h3 id="declarations-heading" class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400 mb-2">Manufacturing, packaging and import info</h3>
        <dl class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-800">
            @foreach ($rows as $row)
                <div class="grid gap-0.5 px-4 py-2.5 sm:grid-cols-[11rem_1fr] sm:gap-3">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ $row['label'] }}</dt>
                    <dd class="break-words font-medium text-zinc-800 dark:text-zinc-200">{{ $row['value'] }}</dd>
                </div>
            @endforeach
        </dl>
    </section>
@endif

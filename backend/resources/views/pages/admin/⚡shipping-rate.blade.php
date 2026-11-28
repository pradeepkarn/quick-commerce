<?php

namespace App\Livewire\Admin;

use App\Fees\Services\FlatShippingRateService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Khilauna's flat shipping rate for sellers, in one form (docs/prompts/settlement-pricing.md). Saving rebuilds the
 * Fee Schedule's shipping slabs for every zone and activates them; commission and other fees stay the same.
 */
new #[Layout('layouts.admin')] #[Title('Shipping Rate')] class extends Component {
    public string $baseKg = '2';

    public string $baseRupees = '90';

    public string $perKgRupees = '35';

    public function mount(FlatShippingRateService $rates): void
    {
        $this->authorize(AdminPermissions::FEES_VIEW);
        if ($current = $rates->current()) {
            $this->baseKg = rtrim(rtrim(number_format($current['base_grams'] / 1000, 3, '.', ''), '0'), '.');
            $this->baseRupees = rtrim(rtrim(number_format($current['base_paise'] / 100, 2, '.', ''), '0'), '.');
            $this->perKgRupees = rtrim(rtrim(number_format($current['per_kg_paise'] / 100, 2, '.', ''), '0'), '.');
        }
    }

    #[Computed]
    public function current(): ?array
    {
        return app(FlatShippingRateService::class)->current();
    }

    /**
     * @return list<array{kg: string, paise: int}>
     */
    #[Computed]
    public function examples(): array
    {
        $base = (int) round((float) $this->baseKg * 1000);
        $basePaise = (int) round((float) $this->baseRupees * 100);
        $perKg = (int) round((float) $this->perKgRupees * 100);
        $rows = [];
        foreach ([500, 2000, 2500, 3000, 5000, 10000, 20000] as $grams) {
            $rows[] = ['kg' => rtrim(rtrim(number_format($grams / 1000, 1), '0'), '.').' kg', 'paise' => FlatShippingRateService::priceFor($grams, $base, $basePaise, $perKg)];
        }

        return $rows;
    }

    public function save(FlatShippingRateService $rates): void
    {
        $this->authorize(AdminPermissions::FEES_MANAGE);
        $this->validate([
            'baseKg' => ['required', 'numeric', 'min:0.1', 'max:10'],
            'baseRupees' => ['required', 'numeric', 'min:0', 'max:5000'],
            'perKgRupees' => ['required', 'numeric', 'min:0', 'max:2000'],
        ]);

        try {
            $schedule = $rates->apply((int) round((float) $this->baseKg * 1000), (int) round((float) $this->baseRupees * 100), (int) round((float) $this->perKgRupees * 100), (int) auth('admin')->id());
        } catch (\DomainException $e) {
            $this->addError('baseKg', $e->getMessage());

            return;
        }
        AdminActivityLogger::log('fees.shipping_rate_saved', $schedule, ['base_kg' => $this->baseKg, 'base_rupees' => $this->baseRupees, 'per_kg_rupees' => $this->perKgRupees]);
        unset($this->current);
        session()->flash('rate_saved', "Saved and active from now (Fee Schedule version {$schedule->version}). Orders already placed keep their old rate.");
    }
}; ?>

@php
    $input = 'w-full rounded-xl border border-zinc-200 bg-zinc-50 px-3.5 py-2 text-sm text-zinc-900 focus:border-zinc-900 focus:bg-white focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $label = 'mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300';
    $money = fn (int $paise) => '₹'.number_format($paise / 100, $paise % 100 === 0 ? 0 : 2);
    $gst = fn (int $paise) => '₹'.number_format($paise * 1.18 / 100, 2);
    $current = $this->current;
@endphp
<div class="max-w-2xl space-y-6" data-test="shipping-rate-page">
    <div>
        <a href="{{ route('admin.fees.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Fee Schedules</a>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Shipping Rate</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            What sellers pay Khilauna to ship a package, the same anywhere in India, by charged weight (the packed weight or the box size, whichever is more).
            18% GST is added on top, which sellers claim back. Sellers never see what the courier costs you.
        </p>
    </div>

    @if (session()->has('rate_saved'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300" data-test="rate-saved">{{ session('rate_saved') }}</div>
    @endif

    @if ($current)
        <p class="text-xs text-zinc-500" data-test="rate-current">
            Now: {{ $money($current['base_paise']) }} up to {{ rtrim(rtrim(number_format($current['base_grams'] / 1000, 3), '0'), '.') }} kg, then +{{ $money($current['per_kg_paise']) }} per kg{{ $current['flat'] ? ', the same in every zone' : ' (zones differ: saving makes them the same)' }}.
        </p>
    @endif

    <form wire:submit="save" class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="sr-base-kg" class="{{ $label }}">Up to (kg)</label>
                <input id="sr-base-kg" type="number" step="0.1" wire:model.live.debounce.400ms="baseKg" class="{{ $input }}" data-test="rate-base-kg" />
                @error('baseKg') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="sr-base" class="{{ $label }}">Seller pays (₹, before GST)</label>
                <input id="sr-base" type="number" step="0.01" wire:model.live.debounce.400ms="baseRupees" class="{{ $input }}" data-test="rate-base" />
                @error('baseRupees') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="sr-per-kg" class="{{ $label }}">Then per extra kg (₹)</label>
                <input id="sr-per-kg" type="number" step="0.01" wire:model.live.debounce.400ms="perKgRupees" class="{{ $input }}" data-test="rate-per-kg" />
                @error('perKgRupees') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>
        </div>
        <p class="text-xs text-zinc-500">Part of a kg counts as a full kg, as Ekart counts it. Above {{ \App\Fees\Services\FlatShippingRateService::MAX_KG }} kg the {{ \App\Fees\Services\FlatShippingRateService::MAX_KG }} kg price applies.</p>

        <table class="w-full text-sm" data-test="rate-examples">
            <thead class="text-xs text-zinc-400"><tr><th class="py-1 text-left font-semibold">Charged weight</th><th class="py-1 text-right font-semibold">Seller pays</th><th class="py-1 text-right font-semibold">With 18% GST</th></tr></thead>
            <tbody class="text-zinc-700 dark:text-zinc-300">
                @foreach ($this->examples as $row)
                    <tr class="border-t border-zinc-100 dark:border-zinc-800"><td class="py-1">{{ $row['kg'] }}</td><td class="py-1 text-right font-semibold">{{ $money($row['paise']) }}</td><td class="py-1 text-right">{{ $gst($row['paise']) }}</td></tr>
                @endforeach
            </tbody>
        </table>

        @can('fees.manage')
            <div class="flex justify-end">
                <button type="submit" wire:confirm="Make this the shipping rate for all new orders?" class="rounded-xl bg-zinc-900 px-5 py-2.5 text-sm font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="rate-save">Save and use from now</button>
            </div>
        @endcan
    </form>
</div>

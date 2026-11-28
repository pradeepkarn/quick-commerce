<?php

namespace App\Livewire\Admin;

use App\Delivery\DeliveryChargeCalculator;
use App\Delivery\DeliveryLine;
use App\Delivery\Models\DeliveryChargeSetting;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Delivery charges (docs/prompts/delivery-charges.md): what customers pay to have a package delivered. Rupees on the
 * page, paise in the database.
 */
new #[Layout('layouts.admin')] #[Title('Delivery Charges')] class extends Component {
    public bool $enabled = false;

    public string $first_slab_grams = '500';

    public string $first_slab_rupees = '99';

    public string $second_slab_grams = '1000';

    public string $second_slab_rupees = '129';

    public string $step_grams = '500';

    public string $step_rupees = '40';

    public string $free_above_rupees = '499';

    public string $free_up_to_grams = '1000';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::SHIPPING_VIEW);

        $s = DeliveryChargeSetting::current();
        $this->enabled = $s->enabled;
        $this->first_slab_grams = (string) $s->first_slab_grams;
        $this->first_slab_rupees = self::rupees($s->first_slab_paise);
        $this->second_slab_grams = (string) $s->second_slab_grams;
        $this->second_slab_rupees = self::rupees($s->second_slab_paise);
        $this->step_grams = (string) $s->step_grams;
        $this->step_rupees = self::rupees($s->step_paise);
        $this->free_above_rupees = $s->free_above_paise === null ? '' : self::rupees($s->free_above_paise);
        $this->free_up_to_grams = (string) $s->free_up_to_grams;
    }

    private static function rupees(int $paise): string
    {
        return rtrim(rtrim(number_format($paise / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'enabled' => ['boolean'],
            'first_slab_grams' => ['required', 'integer', 'min:50', 'max:50000'],
            'first_slab_rupees' => ['required', 'numeric', 'min:0', 'max:10000'],
            'second_slab_grams' => ['required', 'integer', 'gt:first_slab_grams', 'max:50000'],
            'second_slab_rupees' => ['required', 'numeric', 'gte:first_slab_rupees', 'max:10000'],
            'step_grams' => ['required', 'integer', 'min:50', 'max:50000'],
            'step_rupees' => ['required', 'numeric', 'min:0', 'max:10000'],
            'free_above_rupees' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'free_up_to_grams' => ['required', 'integer', 'min:0', 'max:50000'],
        ];
    }

    /** The settings as typed, not yet saved (for the examples). */
    private function draft(): DeliveryChargeSetting
    {
        return new DeliveryChargeSetting([
            'enabled' => true,
            'first_slab_grams' => (int) $this->first_slab_grams,
            'first_slab_paise' => (int) round((float) $this->first_slab_rupees * 100),
            'second_slab_grams' => (int) $this->second_slab_grams,
            'second_slab_paise' => (int) round((float) $this->second_slab_rupees * 100),
            'step_grams' => max(1, (int) $this->step_grams),
            'step_paise' => (int) round((float) $this->step_rupees * 100),
            'free_above_paise' => trim($this->free_above_rupees) === '' ? null : (int) round((float) $this->free_above_rupees * 100),
            'free_up_to_grams' => (int) $this->free_up_to_grams,
        ]);
    }

    /**
     * What a few packages would cost the customer with the numbers on the page.
     *
     * @return list<array{label: string, charge: int}>
     */
    #[Computed]
    public function examples(): array
    {
        $draft = $this->draft();
        $calculator = new class($draft) extends DeliveryChargeCalculator
        {
            public function __construct(private DeliveryChargeSetting $draft) {}

            public function settings(): DeliveryChargeSetting
            {
                return $this->draft;
            }
        };

        $line = fn (int $value, int $grams, bool $heavy = false) => new DeliveryLine(0, 'x', 0, $value * 100, $grams, $heavy);
        $cases = [
            '₹165 item, 200 g' => [$line(165, 200)],
            '₹300 of items, 800 g' => [$line(300, 800)],
            '₹600 of items, 800 g' => [$line(600, 800)],
            '₹650 of items, 3.2 kg' => [$line(650, 3200)],
            '₹600 light items 500 g + heavy item 3 kg' => [$line(600, 500), $line(900, 3000, true)],
        ];

        $rows = [];
        foreach ($cases as $label => $lines) {
            $rows[] = ['label' => $label, 'charge' => $calculator->forPackage('x', $lines)->chargePaise];
        }

        return $rows;
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::SHIPPING_MANAGE);
        $this->validate();

        $setting = DeliveryChargeSetting::query()->firstOrNew();
        $draft = $this->draft();
        $setting->fill([...$draft->only($draft->getFillable()), 'enabled' => $this->enabled])->save();

        AdminActivityLogger::log('shipping.delivery_charges_updated', $setting, $setting->only($setting->getFillable()), auth('admin')->user());

        session()->flash('success', $this->enabled
            ? 'Delivery charges saved and switched on: customers pay them from now on.'
            : 'Delivery charges saved. They are switched off: every package still ships free.');
    }
}; ?>

<div class="max-w-3xl space-y-6">
    @php
        $inputClass = 'w-full rounded-xl border border-zinc-200 bg-zinc-50 px-3.5 py-2 text-sm text-zinc-900 focus:border-zinc-900 focus:bg-white focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:focus:border-white';
        $cardClass = 'rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900';
        $labelClass = 'mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300';
    @endphp
    <div>
        <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Delivery Charges</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            What customers pay to have each package delivered, from its packed weight. Each seller's package is charged on
            its own. Coupons never discount delivery. Product types marked "Heavy or bulky" in
            <a href="{{ route('admin.catalog.verticals') }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">Verticals</a>
            always pay. The seller's own shipping fee is set in Fee Schedules, as before.
        </p>
    </div>

    @if (session()->has('success'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300" data-test="delivery-saved">{{ session('success') }}</div>
    @endif

    <form wire:submit="save" class="space-y-6">
        <section class="{{ $cardClass }} space-y-4">
            <label class="flex items-start gap-3">
                <input type="checkbox" wire:model="enabled" data-test="delivery-enabled" class="mt-0.5 h-4 w-4 rounded border-zinc-300 text-zinc-900" />
                <span>
                    <span class="block text-sm font-medium text-zinc-900 dark:text-white">Charge customers for delivery</span>
                    <span class="block text-xs text-zinc-500 dark:text-zinc-400">Off: every package ships free, as now.</span>
                </span>
            </label>
        </section>

        <section class="{{ $cardClass }} space-y-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Charge by packed weight</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="{{ $labelClass }}" for="first_slab_grams">Up to (grams)</label>
                    <input id="first_slab_grams" type="number" wire:model.live.debounce.500ms="first_slab_grams" class="{{ $inputClass }}" />
                    @error('first_slab_grams') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="first_slab_rupees">Customer pays (₹)</label>
                    <input id="first_slab_rupees" type="text" inputmode="decimal" wire:model.live.debounce.500ms="first_slab_rupees" class="{{ $inputClass }}" />
                    @error('first_slab_rupees') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="second_slab_grams">Up to (grams)</label>
                    <input id="second_slab_grams" type="number" wire:model.live.debounce.500ms="second_slab_grams" class="{{ $inputClass }}" />
                    @error('second_slab_grams') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="second_slab_rupees">Customer pays (₹)</label>
                    <input id="second_slab_rupees" type="text" inputmode="decimal" wire:model.live.debounce.500ms="second_slab_rupees" class="{{ $inputClass }}" />
                    @error('second_slab_rupees') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="step_grams">Then each further (grams)</label>
                    <input id="step_grams" type="number" wire:model.live.debounce.500ms="step_grams" class="{{ $inputClass }}" />
                    @error('step_grams') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="step_rupees">Adds (₹)</label>
                    <input id="step_rupees" type="text" inputmode="decimal" wire:model.live.debounce.500ms="step_rupees" class="{{ $inputClass }}" />
                    @error('step_rupees') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
            <p class="text-xs text-zinc-500 dark:text-zinc-400">Weight is the product's packed weight, or its size weight (L × W × H in cm ÷ 5 grams) when that is more, as couriers charge. A product with no weight counts as 500 g.</p>
        </section>

        <section class="{{ $cardClass }} space-y-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Free delivery</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="{{ $labelClass }}" for="free_above_rupees">Free when a seller's package is worth (₹)</label>
                    <input id="free_above_rupees" type="text" inputmode="decimal" wire:model.live.debounce.500ms="free_above_rupees" placeholder="Never free" class="{{ $inputClass }}" />
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">After coupon. Heavy items do not count. Blank: never free.</p>
                    @error('free_above_rupees') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="free_up_to_grams">Free delivery covers up to (grams)</label>
                    <input id="free_up_to_grams" type="number" wire:model.live.debounce.500ms="free_up_to_grams" class="{{ $inputClass }}" />
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">A heavier package pays for the extra weight only.</p>
                    @error('free_up_to_grams') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </section>

        <section class="{{ $cardClass }} space-y-3">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">With these numbers, one package pays</h2>
            <table class="w-full text-left text-sm" data-test="delivery-examples">
                <tbody class="text-zinc-800 dark:text-zinc-200">
                    @foreach ($this->examples as $row)
                        <tr class="border-t border-zinc-100 first:border-t-0 dark:border-zinc-800">
                            <td class="py-1.5">{{ $row['label'] }}</td>
                            <td class="py-1.5 text-right font-semibold">{{ $row['charge'] > 0 ? '₹'.number_format($row['charge'] / 100) : 'Free' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        <div class="flex justify-end">
            <button type="submit" data-test="delivery-save" class="rounded-xl bg-zinc-900 px-5 py-2.5 text-sm font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">Save</button>
        </div>
    </form>
</div>

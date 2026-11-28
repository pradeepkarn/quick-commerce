<?php

use App\Models\Vertical;
use App\Pricing\SettlementPrice;
use App\Pricing\SettlementPriceCalculator;
use App\Shipping\DTOs\BoxShippingEstimateDto;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * Settlement pricing F1 (docs/prompts/settlement-pricing.md): type what you want in the bank and the box you pack,
 * see the price the customer pays with free delivery. Shows numbers only; nothing is saved.
 *
 * mode "seller": you get → customer price (or the other way round), with Khilauna's shipping rate for the box.
 * mode "maker": the artisan sees only Khilauna's shipping rate for their box, in their language.
 * mode "admin": as seller, plus the couriers' own costs per destination (internal: never shown to sellers).
 */
new class extends Component {
    public string $mode = 'seller';

    /** 'want' = type what you get; 'price' = type the customer price */
    public string $from = 'want';

    public string $amount = '450';

    public ?int $verticalId = null;

    public string $length = '20';

    public string $width = '20';

    public string $height = '5';

    public string $weight = '400';

    public bool $hasPan = true;

    public string $lang = 'en';

    public function mount(string $mode = 'seller', ?int $verticalId = null, string $lang = 'en'): void
    {
        $this->mode = in_array($mode, ['maker', 'admin'], true) ? $mode : 'seller';
        $this->verticalId = $verticalId;
        $this->lang = $lang === 'hi' ? 'hi' : 'en';
        $profile = auth()->user()?->sellerProfile;
        if ($profile !== null) {
            $this->hasPan = ! empty($profile->pan);
        }
    }

    public function t(string $en, string $hi): string
    {
        return $this->lang === 'hi' ? $hi : $en;
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function verticals(): array
    {
        return Vertical::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    #[Computed]
    public function box(): ?BoxShippingEstimateDto
    {
        $l = (int) $this->length;
        $w = (int) $this->width;
        $h = (int) $this->height;
        $g = (int) $this->weight;
        if ($l <= 0 || $w <= 0 || $h <= 0 || $g <= 0 || $l > 300 || $w > 300 || $h > 300 || $g > 100000) {
            return null;
        }

        return app(SettlementPriceCalculator::class)->box($l, $w, $h, $g);
    }

    /** Khilauna's shipping rate for this box, GST included (null without a fee schedule) */
    #[Computed]
    public function rate(): ?int
    {
        return $this->box === null ? null : $this->rateFor($this->box);
    }

    private function rateFor(BoxShippingEstimateDto $box): ?int
    {
        try {
            return app(SettlementPriceCalculator::class)->shippingFor($box);
        } catch (\DomainException) {
            return null;
        }
    }

    /** A thinner box, when it would cost less */
    #[Computed]
    public function thinnerTip(): ?array
    {
        $box = $this->box;
        $h = (int) $this->height;
        if ($box === null || ! $box->sizeDecides() || $h <= 4 || $this->rate === null) {
            return null;
        }
        $thinHeight = max(3, intdiv($h, 2));
        $thin = $this->rateFor(app(SettlementPriceCalculator::class)->box((int) $this->length, (int) $this->width, $thinHeight, (int) $this->weight));

        return $thin !== null && $thin < $this->rate ? ['height' => $thinHeight, 'paise' => $thin] : null;
    }

    #[Computed]
    public function price(): ?SettlementPrice
    {
        $box = $this->box;
        $amount = (int) round((float) str_replace([',', '₹'], '', $this->amount) * 100);
        if ($this->mode === 'maker' || $box === null || $amount <= 0 || $amount > 100000000) {
            return null;
        }
        $gst = (float) (Vertical::whereKey($this->verticalId)->value('gst_rate') ?? 18);
        $calculator = app(SettlementPriceCalculator::class);

        try {
            return $this->from === 'price'
                ? $calculator->forCustomerPrice($amount, $box, $gst, $this->verticalId, $this->hasPan)
                : $calculator->forSettlement($amount, $box, $gst, $this->verticalId, $this->hasPan);
        } catch (\DomainException) {
            return null; // no fee schedule yet
        }
    }
}; ?>

@php
    $money = fn (int $paise) => '₹'.number_format($paise / 100, $paise % 100 === 0 ? 0 : 2);
    $input = 'w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $label = 'mb-1 block text-xs font-semibold text-zinc-600 dark:text-zinc-300';
    $box = $this->box;
    $price = $this->price;
@endphp
<div class="grid gap-6 lg:grid-cols-2" data-test="settlement-calculator">
    {{-- What they type --}}
    <div class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
        @if ($mode !== 'maker')
            <div class="flex gap-2 text-xs font-semibold">
                <button type="button" wire:click="$set('from', 'want')" class="rounded-full px-3 py-1 {{ $from === 'want' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' }}">I know what I want to get</button>
                <button type="button" wire:click="$set('from', 'price')" class="rounded-full px-3 py-1 {{ $from === 'price' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' }}">I know the customer price</button>
            </div>
            <div>
                <label class="{{ $label }}" for="calc-amount">{{ $from === 'price' ? 'Price the customer pays (₹)' : 'You get in your bank (₹)' }}</label>
                <input id="calc-amount" type="text" inputmode="decimal" wire:model.live.debounce.400ms="amount" class="{{ $input }} text-lg font-bold" data-test="calc-amount" />
            </div>
            <div>
                <label class="{{ $label }}" for="calc-vertical">Product type</label>
                <select id="calc-vertical" wire:model.live="verticalId" class="{{ $input }}">
                    <option value="">Choose…</option>
                    @foreach ($this->verticals as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>
        @endif

        <div>
            <p class="{{ $label }}">{{ $this->t('Packed box (outside size, in cm)', 'पैक किया हुआ डिब्बा (बाहर का नाप, सेमी में)') }}</p>
            <div class="grid grid-cols-3 gap-2">
                <input type="number" min="1" wire:model.live.debounce.400ms="length" aria-label="Length" placeholder="L" class="{{ $input }}" data-test="calc-length" />
                <input type="number" min="1" wire:model.live.debounce.400ms="width" aria-label="Width" placeholder="W" class="{{ $input }}" data-test="calc-width" />
                <input type="number" min="1" wire:model.live.debounce.400ms="height" aria-label="Height" placeholder="H" class="{{ $input }}" data-test="calc-height" />
            </div>
        </div>
        <div>
            <label class="{{ $label }}" for="calc-weight">{{ $this->t('Packed weight (grams)', 'पैक के साथ वज़न (ग्राम)') }}</label>
            <input id="calc-weight" type="number" min="1" wire:model.live.debounce.400ms="weight" class="{{ $input }}" data-test="calc-weight" />
        </div>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $this->t('Couriers charge by size or weight, whichever is more. A smaller box means a lower price and more sales.', 'कूरियर नाप या वज़न, जो ज़्यादा हो, उस पर पैसे लेते हैं। छोटा डिब्बा = कम दाम = ज़्यादा बिक्री।') }}</p>
    </div>

    {{-- What it works out --}}
    <div class="space-y-4">
        @if ($price)
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="calc-breakdown">
                <table class="w-full text-sm">
                    <tbody class="text-zinc-700 dark:text-zinc-300">
                        <tr><td class="py-1">You get in your bank</td><td class="py-1 text-right font-bold text-emerald-700 dark:text-emerald-400" data-test="calc-settlement">{{ $money($price->settlementPaise) }}</td></tr>
                        <tr><td class="py-1">+ Khilauna fees (commission, closing, payment)</td><td class="py-1 text-right">{{ $money($price->feesPaise) }}</td></tr>
                        <tr><td class="py-1">+ Shipping fee (Khilauna's flat rate)</td><td class="py-1 text-right" data-test="calc-shipping">{{ $money($price->shippingPaise) }}</td></tr>
                        <tr><td class="py-1">+ Taxes (GST on fees, TCS, TDS)</td><td class="py-1 text-right">{{ $money($price->taxesPaise) }}</td></tr>
                        <tr class="border-t-2 border-zinc-200 dark:border-zinc-700"><td class="py-2 font-bold text-zinc-900 dark:text-white">= Price the customer sees, free delivery</td><td class="py-2 text-right text-lg font-bold text-zinc-900 dark:text-white" data-test="calc-customer-price">{{ $money($price->customerPricePaise) }}</td></tr>
                    </tbody>
                </table>
                @if ($price->gstCreditPaise + $price->tdsCreditPaise > 0)
                    <p class="mt-2 text-xs text-zinc-500">You can claim back {{ $money($price->gstCreditPaise) }} GST/TCS and {{ $money($price->tdsCreditPaise) }} TDS in your tax returns.</p>
                @endif
                <p class="mt-1 text-xs text-zinc-500">You invoice the customer for the whole price on one invoice. Khilauna charges you its flat shipping fee for your box, the same anywhere in India, and you can claim its GST back.</p>
                @unless (config('pricing.live'))
                    <p class="mt-2 rounded-lg bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:bg-sky-500/10 dark:text-sky-200" data-test="calc-preview-note">Preview: this way of pricing starts soon. Until then, orders and payouts follow today's Fee Schedule.</p>
                @endunless
            </div>
        @elseif ($mode !== 'maker' && $box)
            <p class="rounded-xl bg-zinc-50 p-4 text-sm text-zinc-500 dark:bg-zinc-800/60">Type an amount and choose the product type.</p>
        @endif

        @if ($box)
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="calc-box">
                <p class="text-sm font-bold text-zinc-900 dark:text-white">
                    {{ $this->t('Shipping charge for this box', 'इस डिब्बे का शिपिंग चार्ज') }}
                    <span data-test="calc-rate">{{ $this->rate !== null ? $money($this->rate) : '—' }}</span>
                </p>
                <p class="mt-1 text-xs text-zinc-500">
                    {{ $this->t('Charged weight', 'गिना गया वज़न') }} {{ number_format($box->chargeableGrams / 1000, 2) }} kg · {{ $this->t('the same anywhere in India, GST included', 'पूरे भारत में एक जैसा, GST सहित') }}
                    @if ($box->sizeDecides())
                        · <span class="font-semibold text-amber-700 dark:text-amber-400" data-test="calc-size-decides">{{ $this->t('the box size decides it, not the weight', 'यह डिब्बे के नाप से तय हो रहा है, वज़न से नहीं') }}</span>
                    @endif
                </p>
                @if ($mode === 'admin')
                    {{-- Internal: what the couriers charge Khilauna; never shown to sellers or artisans --}}
                    <p class="mt-3 text-xs font-semibold text-zinc-500" data-test="calc-courier-costs">Courier cost to Khilauna (internal): <span data-test="calc-range">{{ $money($box->minPaise()) }}{{ $box->maxPaise() !== $box->minPaise() ? ' – '.$money($box->maxPaise()) : '' }}</span></p>
                    <table class="mt-1 w-full text-xs">
                        <thead class="text-zinc-400"><tr><th class="py-1 text-left font-semibold">Customer in</th><th class="py-1 text-right font-semibold">Paid online</th><th class="py-1 text-right font-semibold">Cash on delivery</th></tr></thead>
                        <tbody class="text-zinc-700 dark:text-zinc-300">
                            @foreach ($box->zones as $row)
                                <tr class="border-t border-zinc-100 dark:border-zinc-800"><td class="py-1">{{ $row['label'] }}</td><td class="py-1 text-right">{{ $money($row['prepaid']) }}</td><td class="py-1 text-right">{{ $money($row['cod']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                @if ($tip = $this->thinnerTip)
                    <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" data-test="calc-tip">
                        {{ $this->t('Tip: a box only '.$tip['height'].' cm deep would cost about '.$money($tip['paise']).'.', 'सुझाव: सिर्फ़ '.$tip['height'].' सेमी गहरा डिब्बा लगभग '.$money($tip['paise']).' का पड़ेगा।') }}
                    </p>
                @endif

            </div>
        @else
            <p class="rounded-xl bg-zinc-50 p-4 text-sm text-zinc-500 dark:bg-zinc-800/60">{{ $this->t('Enter the box size and weight.', 'डिब्बे का नाप और वज़न लिखें।') }}</p>
        @endif
    </div>
</div>

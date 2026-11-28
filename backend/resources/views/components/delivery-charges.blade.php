{{--
    The delivery line of a price summary (docs/prompts/delivery-charges.md): the total, each seller's package when there
    are several, and how much more would bring free delivery. Takes the cart view or the checkout summary.
--}}
@props(['summary'])
@php
    $deliveryCharge = (int) ($summary['delivery_charge'] ?? 0);
    $deliveryPackages = (array) ($summary['delivery_packages'] ?? []);
    $deliveryHints = array_values(array_filter($deliveryPackages, fn ($p) => ! empty($p['add_for_free'])));
@endphp
<div class="space-y-1.5" data-test="delivery-charges">
    <div class="flex justify-between text-zinc-700 dark:text-zinc-300">
        <span>Delivery Charges</span>
        @if ($deliveryCharge > 0)
            <span class="font-medium" data-test="delivery-charge-total">₹{{ number_format($deliveryCharge / 100) }}</span>
        @else
            <span class="text-emerald-600 dark:text-emerald-400 font-medium">Free</span>
        @endif
    </div>

    @if ($deliveryCharge > 0 && count($deliveryPackages) > 1)
        @foreach ($deliveryPackages as $package)
            <div class="flex justify-between pl-3 text-xs text-zinc-500 dark:text-zinc-400" data-test="delivery-package">
                <span>{{ $package['seller_name'] ?? 'Seller' }}</span>
                <span>{{ ($package['charge'] ?? 0) > 0 ? '₹'.number_format($package['charge'] / 100) : 'Free' }}</span>
            </div>
        @endforeach
    @endif

    @foreach ($deliveryHints as $hint)
        <p class="rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" data-test="delivery-free-hint">
            Add ₹{{ number_format(ceil($hint['add_for_free'] / 100)) }} more{{ count($deliveryPackages) > 1 && ! empty($hint['seller_name']) ? ' from '.$hint['seller_name'] : '' }} for free delivery
        </p>
    @endforeach
</div>

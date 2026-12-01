<?php

use App\Models\CustomerOrder;
use App\Orders\Services\AppOrderCharges;

// Customer fees on app orders (sprynt-memory.md, "Customer fees"): delivery, small-cart and handling go to Sprynt,
// the whole tip goes to the rider

function chargedOrder(array $lines): CustomerOrder
{
    return (new CustomerOrder)->forceFill(['bill_snapshot' => ['lines' => $lines]]);
}

test('the platform fees and the rider tip are read from the saved bill, in paise', function () {
    $order = chargedOrder([
        ['code' => 'items', 'amount' => 8000],
        ['code' => 'delivery_fee', 'amount' => 2500],
        ['code' => 'small_cart_fee', 'amount' => 2500],
        ['code' => 'handling_fee', 'amount' => 500],
        ['code' => 'tip', 'amount' => 2000],
    ]);
    $charges = app(AppOrderCharges::class);

    expect($charges->platformFees($order))->toBe(['delivery_fee' => 2500, 'small_cart_fee' => 2500, 'handling_fee' => 500])
        ->and($charges->riderTip($order))->toBe(2000);
});

test('an order without fees or a tip gives none', function () {
    $charges = app(AppOrderCharges::class);

    expect($charges->platformFees(chargedOrder([['code' => 'items', 'amount' => 50000]])))->toBe([])
        ->and($charges->riderTip(chargedOrder([])))->toBe(0)
        ->and($charges->riderTip((new CustomerOrder)->forceFill(['bill_snapshot' => null])))->toBe(0);
});

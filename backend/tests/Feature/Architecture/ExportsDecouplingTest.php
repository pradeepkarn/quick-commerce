<?php

test('App\Exports runs reports through its contract and never reads other modules\' models', function () {
    expect('App\Exports')
        ->not->toUse([
            'App\Orders',
            'App\Settlements',
            'App\Returns',
            'App\Fees',
            'App\Payments',
            'App\Shipping',
            'App\Models\SellerProfile',
        ]);
});

test('App\Settlements reads order details for exports through its own contract', function () {
    expect('App\Settlements\Exports')
        ->not->toUse([
            'App\Orders\Models\Order',
            'App\Orders\Models\SellerOrder',
            'App\Orders\Models\OrderItem',
        ]);
});

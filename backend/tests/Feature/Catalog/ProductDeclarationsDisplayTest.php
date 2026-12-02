<?php

use App\Enums\NetQuantityUnit;

test('unit sale price is MRP per standard unit, or per smaller unit for small packs', function (int $mrp, string $quantity, NetQuantityUnit $unit, string $expected) {
    expect(NetQuantityUnit::unitSalePrice($mrp, $quantity, $unit))->toBe($expected);
})->with([
    'large pack, in kg' => [100000, '2', NetQuantityUnit::Kilogram, '₹500.00 per kg'],
    'grams adding up to a kg' => [100000, '2000', NetQuantityUnit::Gram, '₹500.00 per kg'],
    'small pack, in grams' => [25000, '500', NetQuantityUnit::Gram, '₹0.50 per g'],
    'half a kg counts as a small pack' => [25000, '0.5', NetQuantityUnit::Kilogram, '₹0.50 per g'],
    'litres' => [30000, '1.5', NetQuantityUnit::Litre, '₹200.00 per l'],
    'small pack, in ml' => [9900, '100', NetQuantityUnit::Millilitre, '₹0.99 per ml'],
    'metres' => [50000, '200', NetQuantityUnit::Centimetre, '₹250.00 per m'],
    'small pack, in cm' => [5000, '50', NetQuantityUnit::Centimetre, '₹1.00 per cm'],
    'square metres' => [90000, '3', NetQuantityUnit::SquareMetre, '₹300.00 per m²'],
    'pieces' => [80000, '4', NetQuantityUnit::Count, '₹200.00 per piece'],
    'pairs' => [80000, '2', NetQuantityUnit::Pair, '₹400.00 per pair'],
]);

test('unit sale price is left out without a usable net quantity', function () {
    expect(NetQuantityUnit::unitSalePrice(100000, null, NetQuantityUnit::Gram))->toBeNull()
        ->and(NetQuantityUnit::unitSalePrice(100000, '0', NetQuantityUnit::Gram))->toBeNull()
        ->and(NetQuantityUnit::unitSalePrice(100000, '5', null))->toBeNull();
});

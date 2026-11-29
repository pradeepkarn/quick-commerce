<?php

namespace App\Enums;

/**
 * The mark on a food pack (Food Safety and Standards (Labelling and Display) Regulations): green for vegetarian,
 * brown for non-vegetarian. Egg products are non-vegetarian on the pack but shown as "Contains egg" to customers.
 * Not food: no mark (null on the product).
 */
enum FoodMark: string
{
    case Veg = 'veg';
    case NonVeg = 'non_veg';
    case Egg = 'egg';

    public function label(): string
    {
        return match ($this) {
            self::Veg => 'Vegetarian',
            self::NonVeg => 'Non-vegetarian',
            self::Egg => 'Contains egg',
        };
    }

    /** True only for the green mark (the customer app's `isVeg`). */
    public function isVeg(): bool
    {
        return $this === self::Veg;
    }
}

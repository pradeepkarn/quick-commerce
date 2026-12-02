<?php

namespace App\Enums;

/**
 * Standard units for the net quantity declaration (Legal Metrology (Packaged Commodities) Rules, 2011).
 */
enum NetQuantityUnit: string
{
    case Gram = 'g';
    case Kilogram = 'kg';
    case Millilitre = 'ml';
    case Litre = 'l';
    case Centimetre = 'cm';
    case Metre = 'm';
    case SquareMetre = 'sq_m';
    case Count = 'count';
    case Pair = 'pair';
    case Pack = 'pack';

    public function label(): string
    {
        return match ($this) {
            self::Gram => 'Grams (g)',
            self::Kilogram => 'Kilograms (kg)',
            self::Millilitre => 'Millilitres (ml)',
            self::Litre => 'Litres (l)',
            self::Centimetre => 'Centimetres (cm)',
            self::Metre => 'Metres (m)',
            self::SquareMetre => 'Square metres (m²)',
            self::Count => 'Number of pieces (N)',
            self::Pair => 'Pairs',
            self::Pack => 'Packs',
        };
    }

    /**
     * Short symbol printed after the quantity, e.g. "500 g", "1 N".
     */
    public function symbol(): string
    {
        return match ($this) {
            self::SquareMetre => 'm²',
            self::Count => 'N',
            default => $this->value,
        };
    }

    /**
     * The unit sale price the rules ask for: MRP per 1 kg, 1 l, 1 m or 1 m² (per g, ml or cm for packs smaller than
     * those), or per piece or pair. e.g. "₹249.50 per kg".
     */
    public static function unitSalePrice(int $mrpPaise, float|string|null $quantity, ?self $unit): ?string
    {
        if ($unit === null || ! is_numeric($quantity) || (float) $quantity <= 0) {
            return null;
        }

        [$perUnit, $name] = match ($unit) {
            self::Gram, self::Kilogram => self::inLargerUnit((float) $quantity * ($unit === self::Kilogram ? 1000 : 1), 1000, 'g', 'kg'),
            self::Millilitre, self::Litre => self::inLargerUnit((float) $quantity * ($unit === self::Litre ? 1000 : 1), 1000, 'ml', 'l'),
            self::Centimetre, self::Metre => self::inLargerUnit((float) $quantity * ($unit === self::Metre ? 100 : 1), 100, 'cm', 'm'),
            self::SquareMetre => [(float) $quantity, 'm²'],
            self::Count => [(float) $quantity, 'piece'],
            self::Pair => [(float) $quantity, 'pair'],
            self::Pack => [(float) $quantity, 'pack'],
        };

        return '₹'.number_format($mrpPaise / 100 / $perUnit, 2)." per {$name}";
    }

    /**
     * @return array{0: float, 1: string} the quantity to divide by, and the unit it is in
     */
    private static function inLargerUnit(float $small, int $perLarge, string $smallName, string $largeName): array
    {
        return $small < $perLarge ? [$small, $smallName] : [$small / $perLarge, $largeName];
    }

    public static function format(float|string|null $quantity, ?self $unit): ?string
    {
        if ($quantity === null || $unit === null) {
            return null;
        }

        $number = rtrim(rtrim(number_format((float) $quantity, 3, '.', ''), '0'), '.');

        return match ($unit) {
            self::Pair => $number.' '.((float) $quantity === 1.0 ? 'pair' : 'pairs'),
            self::Pack => $number.' '.((float) $quantity === 1.0 ? 'pack' : 'packs'),
            default => $number.' '.$unit->symbol(),
        };
    }

    /**
     * The size as shoppers and sellers read it in the apps: like format(), but pieces are "1 piece" / "6 pieces"
     * instead of the declaration's "N".
     */
    public static function shopperLabel(float|string|null $quantity, ?self $unit): ?string
    {
        if ($unit === self::Count && $quantity !== null) {
            $number = rtrim(rtrim(number_format((float) $quantity, 3, '.', ''), '0'), '.');

            return $number.' '.((float) $quantity === 1.0 ? 'piece' : 'pieces');
        }

        return self::format($quantity, $unit);
    }
}

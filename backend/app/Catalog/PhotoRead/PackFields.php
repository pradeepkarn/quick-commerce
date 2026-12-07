<?php

namespace App\Catalog\PhotoRead;

use App\Catalog\Support\Countries;

/**
 * The fields Snap to add reads off a pack, the instructions every reader gives the AI, and the server-side clean-up of
 * its answer. The AI is never trusted: a value that does not look right (a 13-digit FSSAI number, a unit we do not
 * sell in, a product type not on our list) is dropped, so the seller types it instead.
 */
final class PackFields
{
    /** Field => what the AI is told to read. Every value comes back as text or null. */
    public const FIELDS = [
        'brand' => 'Brand name as printed, e.g. "Amul".',
        'name' => 'Product name as printed on the front, brand included when it is part of the name, without the pack size, e.g. "Amul Gold Full Cream Milk".',
        'genericName' => 'Common or generic name of the commodity as printed, e.g. "Biscuits".',
        'netQuantity' => 'Net quantity number only, e.g. "500" for "Net Qty 500 g".',
        'netQuantityUnit' => 'Unit of the net quantity: one of g, kg, ml, l, count, pack.',
        'mrp' => 'Printed MRP in rupees, number only, e.g. "20.00" for "MRP ₹20.00 (incl. of all taxes)".',
        'foodMark' => 'veg for the green dot-in-square mark, non_veg for the brown/red triangle or dot mark, egg if it says it contains egg; null if no mark is printed.',
        'fssaiLicence' => 'FSSAI licence or registration number: exactly 14 digits, printed next to the FSSAI logo.',
        'ingredients' => 'Ingredients list copied as printed.',
        'allergens' => 'Allergen statement as printed, e.g. "Contains milk and nuts".',
        'manufacturerName' => 'Name of the manufacturer ("Mfd. by" / "Manufactured by").',
        'manufacturerAddress' => 'Full address of the manufacturer as printed.',
        'packerName' => 'Name of the packer or marketer ("Packed by" / "Marketed by"), if different from the manufacturer.',
        'packerAddress' => 'Address of the packer or marketer as printed.',
        'countryOfOrigin' => 'Country of origin as a 2-letter ISO code, e.g. "IN" for India.',
        'shelfLife' => 'Shelf life or best before as printed, e.g. "Best before 9 months from manufacture".',
        'barcode' => 'Barcode digits printed under the barcode (EAN-13, EAN-8 or UPC), digits only.',
        'productTypeId' => 'The id of the product type from the list given that best fits this product.',
    ];

    private const UNITS = [
        'g' => 'g', 'gm' => 'g', 'gms' => 'g', 'gram' => 'g', 'grams' => 'g', 'gr' => 'g',
        'kg' => 'kg', 'kgs' => 'kg', 'kilogram' => 'kg',
        'ml' => 'ml', 'millilitre' => 'ml', 'milliliter' => 'ml',
        'l' => 'l', 'ltr' => 'l', 'litre' => 'l', 'liter' => 'l', 'lt' => 'l',
        'count' => 'count', 'pcs' => 'count', 'pc' => 'count', 'pieces' => 'count', 'n' => 'count', 'nos' => 'count', 'u' => 'count',
        'pack' => 'pack', 'packet' => 'pack',
    ];

    private const MAX_LENGTH = [
        'brand' => 100, 'name' => 180, 'genericName' => 120, 'ingredients' => 1000, 'allergens' => 300, 'manufacturerName' => 150,
        'manufacturerAddress' => 500, 'packerName' => 150, 'packerAddress' => 500, 'shelfLife' => 150,
    ];

    /**
     * The instructions for the AI.
     *
     * @param  list<array{id: string, name: string, category: string}>  $productTypes
     */
    public static function prompt(array $productTypes): string
    {
        $lines = [];
        foreach (self::FIELDS as $field => $what) {
            $lines[] = "- {$field}: {$what}";
        }
        $types = array_map(fn (array $t) => "{$t['id']}: {$t['name']} ({$t['category']})", $productTypes);

        return implode("\n", [
            'You read the printed label of an Indian grocery or household product from photos of its pack, for a shop listing.',
            'Photos can show the front, the back label and the sides of the same pack.',
            'Rules:',
            '- Copy only what is printed and readable. Never guess, never fill in from what you know about the brand.',
            '- A field you cannot read, or that is not printed, has value null and sure false.',
            '- sure is true only when the text is sharp and you read every character; small or blurred print is sure false.',
            '- If the photos are not of a product pack, give every field null.',
            '',
            'Fields:',
            ...$lines,
            '',
            'Product types (id: name (category)):',
            ...($types !== [] ? $types : ['(none)']),
        ]);
    }

    /**
     * JSON Schema of the answer: every field an object of value (text or null) and sure.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $field = [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => ['string', 'null']],
                'sure' => ['type' => 'boolean'],
            ],
            'required' => ['value', 'sure'],
        ];

        return [
            'type' => 'object',
            'properties' => array_map(fn () => $field, self::FIELDS),
            'required' => array_keys(self::FIELDS),
        ];
    }

    /**
     * Clean the AI's answer. Every field comes back, value null when unread or not believable.
     *
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $productTypeIds
     * @return array<string, array{value: string|int|float|null, sure: bool}>
     */
    public static function clean(array $raw, array $productTypeIds): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $item = is_array($raw[$field] ?? null) ? $raw[$field] : [];
            $text = is_scalar($item['value'] ?? null) ? trim((string) $item['value']) : '';
            $value = $text === '' || strtolower($text) === 'null' ? null : self::value($field, $text, $productTypeIds);
            $out[$field] = ['value' => $value, 'sure' => $value !== null && ($item['sure'] ?? false) === true];
        }

        // A quantity without a unit we sell in (or the other way round) is no use
        if (($out['netQuantity']['value'] ?? null) === null || ($out['netQuantityUnit']['value'] ?? null) === null) {
            $out['netQuantity'] = $out['netQuantityUnit'] = ['value' => null, 'sure' => false];
        }

        return $out;
    }

    /** @param  list<string>  $productTypeIds */
    private static function value(string $field, string $text, array $productTypeIds): string|int|float|null
    {
        switch ($field) {
            case 'netQuantity':
                $n = (float) str_replace(',', '', $text);

                return is_numeric(str_replace(',', '', $text)) && $n > 0 && $n <= 100000 ? $n : null;
            case 'netQuantityUnit':
                return self::UNITS[strtolower(rtrim($text, '.'))] ?? null;
            case 'mrp':
                $rupees = preg_replace('/[^0-9.]/', '', $text) ?? '';
                $paise = is_numeric($rupees) ? (int) round(((float) $rupees) * 100) : 0;

                return $paise >= 100 && $paise <= 100_000_000 ? $paise : null;
            case 'foodMark':
                $mark = str_replace(['-', ' '], '_', strtolower($text));

                return in_array($mark, ['veg', 'non_veg', 'egg'], true) ? $mark : ($mark === 'nonveg' ? 'non_veg' : null);
            case 'fssaiLicence':
                $digits = preg_replace('/\s+/', '', $text) ?? '';

                return preg_match('/^[0-9]{14}$/D', $digits) === 1 ? $digits : null;
            case 'barcode':
                $digits = preg_replace('/\s+/', '', $text) ?? '';

                return preg_match('/^[0-9]{8,14}$/D', $digits) === 1 ? $digits : null;
            case 'countryOfOrigin':
                $code = strtoupper($text);
                if (strtolower($text) === 'india') {
                    $code = Countries::INDIA;
                }

                return in_array($code, Countries::codes(), true) ? $code : null;
            case 'productTypeId':
                return in_array($text, $productTypeIds, true) ? $text : null;
            default:
                return mb_substr($text, 0, self::MAX_LENGTH[$field] ?? 300);
        }
    }
}

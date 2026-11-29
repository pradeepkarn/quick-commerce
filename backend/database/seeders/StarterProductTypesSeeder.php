<?php

namespace Database\Seeders;

use App\Enums\AttributeType;
use App\Models\Category;
use App\Models\Vertical;
use App\Models\VerticalAttribute;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Sprynt's starter product types (docs/prompts/product-form.md in the Sprynt root, P1): groceries, household, toys
 * and lamps, each with the fields its product form asks for, grouped under headings. Safe to run again: it only adds
 * what is missing and never changes a type or field that already exists (admin may have edited it).
 *
 * Live server: php artisan db:seed --class=StarterProductTypesSeeder --force
 *
 * HSN codes and GST rates are a starting point taken from the rates after the September 2025 GST changes. They MUST be
 * checked by a CA before launch, and are edited per product type in admin.
 */
class StarterProductTypesSeeder extends Seeder
{
    private const FOOD = 'Food information';

    private const ABOUT = 'About the product';

    private const SAFETY = 'Safety';

    private const CARE = 'Size and care';

    public function run(): void
    {
        foreach ($this->catalogue() as $sort => [$top, $subs]) {
            $parent = $this->category($top, null, $sort + 1);
            foreach ($subs as $subSort => [$sub, $types]) {
                $category = $this->category($sub, $parent->id, $subSort + 1);
                foreach ($types as $type) {
                    $this->type($category, $type);
                }
            }
        }
    }

    /**
     * Top category → sub-category → product types: [name, hsn, gst, flags, fields].
     *
     * @return list<array{0: string, 1: list<array{0: string, 1: list<array{0: string, 1: string, 2: float, 3: list<string>, 4: list<array<string, mixed>>}>}>}>
     */
    private function catalogue(): array
    {
        $packaged = $this->packagedFoodFields();
        $fresh = $this->freshFoodFields();
        $staples = [
            ...$packaged,
            [
                ...$this->field('Pack size', self::FOOD, false, 'Choose the sizes you sell', AttributeType::Select, ['250 g', '500 g', '1 kg', '2 kg', '5 kg', '10 kg']),
                'is_variant' => true,
            ],
        ];

        return [
            ['Fruits & Vegetables', [
                ['Fresh Vegetables', [['Fresh Vegetables', '0709', 0, ['fssai'], $fresh]]],
                ['Fresh Fruits', [['Fresh Fruits', '0810', 0, ['fssai'], $fresh]]],
            ]],
            ['Dairy, Bread & Eggs', [
                ['Milk & Curd', [
                    ['Milk', '0401', 0, ['fssai'], $packaged],
                    ['Curd & Yogurt', '0403', 5, ['fssai'], $packaged],
                ]],
                ['Butter, Cheese & Paneer', [['Butter & Cheese', '0405', 5, ['fssai'], $packaged]]],
                ['Bread & Eggs', [
                    ['Bread', '1905', 0, ['fssai'], $packaged],
                    ['Eggs', '0407', 0, ['fssai'], $fresh],
                ]],
            ]],
            ['Snacks & Biscuits', [
                ['Chips & Namkeen', [['Chips & Namkeen', '2106', 5, ['fssai'], $packaged]]],
                ['Biscuits & Cookies', [['Biscuits & Cookies', '1905', 5, ['fssai'], $packaged]]],
            ]],
            ['Drinks & Juices', [
                ['Juices', [['Fruit Juices', '2009', 5, ['fssai'], $packaged]]],
                ['Soft Drinks', [['Soft Drinks', '2202', 40, ['fssai'], $packaged]]],
            ]],
            ['Atta, Rice, Dal & Oil', [
                ['Atta & Rice', [
                    ['Atta & Flours', '1101', 5, ['fssai'], $staples],
                    ['Rice', '1006', 5, ['fssai'], $staples],
                ]],
                ['Dal & Pulses', [['Dal & Pulses', '0713', 5, ['fssai'], $staples]]],
                ['Oil & Ghee', [['Edible Oils', '1508', 5, ['fssai'], $packaged]]],
            ]],
            ['Cleaning & Household', [
                ['Cleaners', [['Cleaners & Detergents', '3402', 18, [], $this->householdFields()]]],
                ['Tissues & Foils', [['Tissues & Kitchen Rolls', '4818', 18, [], $this->householdFields()]]],
            ]],
            ['Toys & Games', [
                ['Toys', [['Learning Toys', '9503', 5, ['bis'], $this->toyFields()]]],
            ]],
            ['Home & Decor', [
                ['Lamps & Lighting', [['Lamps & Night Lights', '9405', 18, [], $this->decorFields()]]],
            ]],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function packagedFoodFields(): array
    {
        return [
            $this->field('Shelf life', self::FOOD, true, 'As printed on the pack, e.g. "6 months" or "Best before 9 months from packing"'),
            $this->field('Ingredients', self::FOOD, true, 'Copy the ingredients list from the pack'),
            $this->field('Allergens', self::FOOD, false, 'e.g. "Contains milk, nuts". Leave empty if the pack lists none'),
            $this->field('Storage instructions', self::FOOD, false, 'e.g. "Keep refrigerated below 4°C"'),
            $this->field('Nutrition information', self::FOOD, false, 'Per 100 g, as on the pack (optional)'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function freshFoodFields(): array
    {
        return [
            $this->field('Shelf life', self::FOOD, true, 'How long it stays fresh, e.g. "3–4 days in the fridge"'),
            $this->field('Storage instructions', self::FOOD, false, 'e.g. "Store in a cool, dry place"'),
            $this->field('Origin', self::ABOUT, false, 'State or region it comes from, e.g. "Nashik, Maharashtra"'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function householdFields(): array
    {
        return [
            $this->field('How to use', self::ABOUT, false, 'Short directions from the pack'),
            $this->field('Safety warnings', self::SAFETY, false, 'e.g. "Keep out of reach of children"'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function toyFields(): array
    {
        return [
            $this->field('Age group', self::ABOUT, true, 'The age printed on the box', AttributeType::Select, ['0–2 years', '3–5 years', '6–8 years', '9–12 years', '12+ years']),
            $this->field('Material', self::ABOUT, false, 'e.g. "Wood, non-toxic paint"'),
            $this->field('Safety warnings', self::SAFETY, false, 'e.g. "Small parts. Not for children under 3"'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function decorFields(): array
    {
        return [
            $this->field('Material', self::ABOUT, false, 'e.g. "MDF wood, acrylic"'),
            $this->field('Dimensions', self::CARE, false, 'Length × width × height, e.g. "20 × 15 × 10 cm"'),
            $this->field('Care instructions', self::CARE, false, 'e.g. "Wipe with a dry cloth"'),
        ];
    }

    /**
     * @param  list<string>  $options
     * @return array<string, mixed>
     */
    private function field(string $name, string $group, bool $required, string $help, AttributeType $type = AttributeType::Text, array $options = []): array
    {
        return [
            'name' => $name,
            'code' => Str::slug($name, '_'),
            'group' => $group,
            'is_required' => $required,
            'help' => $help,
            'type' => $type,
            'options' => $options === [] ? null : array_map(fn (string $o) => ['label' => $o, 'value' => Str::slug($o, '_'), 'is_active' => true], $options),
        ];
    }

    private function category(string $name, ?int $parentId, int $sort): Category
    {
        return Category::firstOrCreate(
            ['slug' => Str::slug($name)],
            ['name' => $name, 'parent_id' => $parentId, 'sort_order' => $sort, 'is_active' => true],
        );
    }

    /**
     * @param  array{0: string, 1: string, 2: float|int, 3: list<string>, 4: list<array<string, mixed>>}  $type
     */
    private function type(Category $category, array $type): void
    {
        [$name, $hsn, $gst, $flags, $fields] = $type;

        $vertical = Vertical::firstOrCreate(['slug' => Str::slug($name)], [
            'category_id' => $category->id,
            'name' => $name,
            'hsn_code' => $hsn,
            'gst_rate' => (float) $gst,
            'is_active' => true,
            'requires_fssai' => in_array('fssai', $flags, true),
            'requires_bis' => in_array('bis', $flags, true),
        ]);

        foreach ($fields as $i => $field) {
            VerticalAttribute::firstOrCreate(
                ['vertical_id' => $vertical->id, 'code' => $field['code']],
                $field + ['is_variant' => false, 'sort_order' => $i + 1],
            );
        }
    }
}

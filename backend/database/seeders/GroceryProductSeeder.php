<?php

namespace Database\Seeders;

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\BrandStatus;
use App\Enums\FoodMark;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\Vertical;
use App\Services\ProductBuyBoxService;
use App\Services\UpidGenerator;
use App\Services\VariantKeyNormalizer;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Seeds Blinkit-style grocery & household products for the demo seller so both the
 * seller panel (/seller/products) and the customer app (/api/v1/customer/*) have
 * realistic quick-commerce items with net quantities, food marks, and FSSAI declarations.
 */
class GroceryProductSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([OriginItemsSellersSeeder::FARIDABAD_STORE, OriginItemsSellersSeeder::NOIDA_STORE] as $storeId) {
            $store = Store::withoutGlobalScope(MerchantScope::class)->with('merchant')->find($storeId);
            if ($store?->merchant?->status === SellerStatus::Approved) {
                $this->seedStore($store->merchant, $storeId);
            }
        }
    }

    private function seedStore(SellerProfile $seller, string $storeId): void
    {
        $genericBrand = Brand::firstOrCreate(
            ['slug' => 'sprynt-fresh'],
            [
                'name' => 'WaahShop Fresh',
                'status' => BrandStatus::Approved,
            ]
        );

        $verticals = Vertical::all()->keyBy('slug');
        $imagePaths = $this->ensurePlaceholderImages();

        foreach ($this->items() as $index => $item) {
            $vertical = $verticals->get($item['vertical']);
            if (! $vertical) {
                continue;
            }

            $brand = $this->resolveBrand($item['brand'], $genericBrand);
            $firstVariant = $item['variants'][0];
            $slug = Str::slug($item['title']);

            $product = Product::updateOrCreate(
                ['slug' => $slug],
                [
                    'vertical_id' => $vertical->id,
                    'brand_id' => $brand->id,
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'highlights' => $item['highlights'],
                    'specs' => $item['specs'] ?? [],
                    'food_mark' => $item['food_mark'],
                    'net_quantity' => $firstVariant['qty'],
                    'net_quantity_unit' => $firstVariant['unit'],
                    'qc_status' => ProductQcStatus::Approved,
                ]
            );

            $imgPath = $imagePaths[$item['image_key']] ?? $imagePaths['fresh-vegetables'];
            ProductImage::updateOrCreate(
                [
                    'product_id' => $product->id,
                    'sort_order' => 1,
                ],
                [
                    'path' => $imgPath,
                    'is_primary' => true,
                    'status' => ProductImageStatus::Live,
                ]
            );

            SellerProductDeclaration::updateOrCreate(
                [
                    'seller_profile_id' => $seller->id,
                    'product_id' => $product->id,
                ],
                [
                    'country_of_origin' => 'India',
                    'manufacturer_name' => $item['brand'] ?: 'WaahShop Fresh Farms',
                    'manufacturer_address' => 'Plot 42, MIDC Industrial Area, Andheri East, Mumbai 400093',
                    'packer_name' => 'WaahShop Fresh Packing Unit',
                    'packer_address' => 'Plot 42, MIDC Industrial Area, Andheri East, Mumbai 400093',
                    'consumer_care' => 'support@waahshop.com | +91 9876543210',
                    'fssai_licence' => $vertical->requires_fssai ? '11524001000123' : null,
                    'declared_at' => now(),
                ]
            );

            foreach ($item['variants'] as $vIdx => $vData) {
                $attrs = ['pack_size' => $vData['label']];
                $variantKey = VariantKeyNormalizer::normalize($attrs);

                $variant = ProductVariant::updateOrCreate(
                    [
                        'product_id' => $product->id,
                        'variant_key' => $variantKey,
                    ],
                    [
                        'upid' => UpidGenerator::generate(),
                        'variant_attributes' => $attrs,
                        'barcode' => '8909'.str_pad((string) ($product->id * 100 + $vIdx), 9, '0', STR_PAD_LEFT),
                        'net_quantity' => $vData['qty'],
                        'net_quantity_unit' => $vData['unit'],
                        'weight' => 0.5,
                        'dimensions' => ['length' => 15, 'width' => 12, 'height' => 8],
                        'qc_status' => VariantQcStatus::Approved,
                    ]
                );

                Listing::updateOrCreate(
                    [
                        'store_id' => $storeId,
                        'product_variant_id' => $variant->id,
                    ],
                    [
                        'seller_profile_id' => $seller->id,
                        'sku' => 'SPRYNT-GROC-'.$product->id.'-'.($vIdx + 1),
                        'mrp' => $vData['mrp'],
                        'selling_price' => $vData['price'],
                        'stock' => $vData['stock'],
                        'max_per_order' => $vData['max_per_order'] ?? 8,
                        'status' => ListingStatus::Active,
                    ]
                );
            }
        }

        app(ProductBuyBoxService::class)->refreshAll();
    }

    private function resolveBrand(?string $name, Brand $fallback): Brand
    {
        if (! $name) {
            return $fallback;
        }

        return Brand::firstOrCreate(
            ['slug' => Str::slug($name)],
            [
                'name' => $name,
                'status' => BrandStatus::Approved,
            ]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(): array
    {
        return [
            // Fresh Vegetables
            [
                'vertical' => 'fresh-vegetables',
                'brand' => null,
                'title' => 'Onion (Pyaz)',
                'description' => 'Farm-fresh red onions, handpicked daily for crispness and rich flavour.',
                'highlights' => ['Sourced daily from Nashik farms', 'Hygienically sorted & packed', 'Ideal for everyday cooking'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-vegetables',
                'variants' => [
                    ['label' => '1 kg', 'qty' => 1, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 4500, 'price' => 3600, 'stock' => 80],
                    ['label' => '2 kg', 'qty' => 2, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 9000, 'price' => 6900, 'stock' => 40],
                ],
            ],
            [
                'vertical' => 'fresh-vegetables',
                'brand' => null,
                'title' => 'Tomato (Hybrid)',
                'description' => 'Juicy, firm hybrid tomatoes perfect for curries, salads, and gravies.',
                'highlights' => ['Plump & juicy', 'Direct from farm', 'Shelf life 4 days'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-vegetables',
                'variants' => [
                    ['label' => '500 g', 'qty' => 500, 'unit' => NetQuantityUnit::Gram, 'mrp' => 3000, 'price' => 2400, 'stock' => 60],
                    ['label' => '1 kg', 'qty' => 1, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 5800, 'price' => 4500, 'stock' => 35],
                ],
            ],
            [
                'vertical' => 'fresh-vegetables',
                'brand' => null,
                'title' => 'Potato (Aloo)',
                'description' => 'Clean, earthy table potatoes suited for boiling, roasting, and frying.',
                'highlights' => ['Washed & sorted', 'Rich in carbohydrates', 'Shelf life 10 days'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-vegetables',
                'variants' => [
                    ['label' => '1 kg', 'qty' => 1, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 4000, 'price' => 3400, 'stock' => 90],
                ],
            ],
            [
                'vertical' => 'fresh-vegetables',
                'brand' => null,
                'title' => 'Coriander Bunch (Dhaniya)',
                'description' => 'Aromatic fresh green coriander leaves to garnish every Indian dish.',
                'highlights' => ['Picked morning-fresh', 'Fragrant leaves', 'Shelf life 2 days'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-vegetables',
                'variants' => [
                    ['label' => '100 g', 'qty' => 100, 'unit' => NetQuantityUnit::Gram, 'mrp' => 1500, 'price' => 1200, 'stock' => 25],
                ],
            ],
            [
                'vertical' => 'fresh-vegetables',
                'brand' => null,
                'title' => 'Bhindi (Lady Finger)',
                'description' => 'Tender, fresh green bhindi (okra) handpicked daily for stir-fries and curries.',
                'highlights' => ['Tender & fresh pods', 'Picked daily', 'Shelf life 3 days'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-vegetables',
                'variants' => [
                    ['label' => '500 g', 'qty' => 500, 'unit' => NetQuantityUnit::Gram, 'mrp' => 4000, 'price' => 3900, 'stock' => 40],
                ],
            ],

            // Fresh Fruits
            [
                'vertical' => 'fresh-fruits',
                'brand' => null,
                'title' => 'Banana (Robusta)',
                'description' => 'Naturally ripened sweet Robusta bananas, packed with potassium and energy.',
                'highlights' => ['Carbide-free ripening', 'Great pre-workout snack', 'Shelf life 3 days'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-fruits',
                'variants' => [
                    ['label' => '6 pcs', 'qty' => 6, 'unit' => NetQuantityUnit::Count, 'mrp' => 6000, 'price' => 4900, 'stock' => 50],
                ],
            ],
            [
                'vertical' => 'fresh-fruits',
                'brand' => null,
                'title' => 'Apple (Shimla)',
                'description' => 'Crisp, sweet Shimla apples straight from Himachal orchards.',
                'highlights' => ['Crunchy & juicy', 'Rich in dietary fibre', 'Shelf life 10 days'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'fresh-fruits',
                'variants' => [
                    ['label' => '4 pcs', 'qty' => 4, 'unit' => NetQuantityUnit::Count, 'mrp' => 18000, 'price' => 14900, 'stock' => 30],
                ],
            ],

            // Dairy, Bread & Eggs
            [
                'vertical' => 'milk',
                'brand' => 'Morning Farm',
                'title' => 'Morning Farm Toned Milk',
                'description' => 'Pasteurised toned milk with 3% fat, delivered chilled in minutes.',
                'highlights' => ['No preservatives', 'Fortified with Vitamin A & D', 'Chilled cold-chain'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'dairy',
                'variants' => [
                    ['label' => '500 ml', 'qty' => 500, 'unit' => NetQuantityUnit::Millilitre, 'mrp' => 2900, 'price' => 2800, 'stock' => 120],
                    ['label' => '1 L', 'qty' => 1, 'unit' => NetQuantityUnit::Litre, 'mrp' => 5800, 'price' => 5600, 'stock' => 80],
                ],
            ],
            [
                'vertical' => 'curd-yogurt',
                'brand' => 'Morning Farm',
                'title' => 'Morning Farm Fresh Curd',
                'description' => 'Thick, creamy, and naturally set dahi made from pure pasteurised milk.',
                'highlights' => ['Thick & creamy texture', 'Rich in probiotics', 'Zero added sugar'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'dairy',
                'variants' => [
                    ['label' => '400 g', 'qty' => 400, 'unit' => NetQuantityUnit::Gram, 'mrp' => 4500, 'price' => 4200, 'stock' => 45],
                ],
            ],
            [
                'vertical' => 'butter-cheese',
                'brand' => 'Creamline',
                'title' => 'Creamline Salted Butter',
                'description' => 'Rich, creamy salted table butter for toast, parathas, and baking.',
                'highlights' => ['Made from fresh cream', 'Classic salted taste', '80% milk fat'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'dairy',
                'variants' => [
                    ['label' => '100 g', 'qty' => 100, 'unit' => NetQuantityUnit::Gram, 'mrp' => 6200, 'price' => 6000, 'stock' => 40],
                    ['label' => '500 g', 'qty' => 500, 'unit' => NetQuantityUnit::Gram, 'mrp' => 29500, 'price' => 28000, 'stock' => 20],
                ],
            ],
            [
                'vertical' => 'bread',
                'brand' => 'Oven Story',
                'title' => 'Oven Story Brown Bread',
                'description' => 'Soft whole-wheat brown bread baked fresh every morning.',
                'highlights' => ['High fibre whole wheat', 'Zero trans fat', 'Freshly baked'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'dairy',
                'variants' => [
                    ['label' => '400 g', 'qty' => 400, 'unit' => NetQuantityUnit::Gram, 'mrp' => 5500, 'price' => 4500, 'stock' => 30],
                ],
            ],
            [
                'vertical' => 'eggs',
                'brand' => 'Hen House',
                'title' => 'Hen House Farm Fresh Eggs',
                'description' => 'Clean, protein-rich white shell eggs sourced from cage-free farms.',
                'highlights' => ['6 g protein per egg', 'UV-sanitised shells', 'Crack-safe tray'],
                'food_mark' => FoodMark::Egg,
                'image_key' => 'dairy',
                'variants' => [
                    ['label' => '6 pcs', 'qty' => 6, 'unit' => NetQuantityUnit::Count, 'mrp' => 6000, 'price' => 5600, 'stock' => 40],
                    ['label' => '12 pcs', 'qty' => 12, 'unit' => NetQuantityUnit::Count, 'mrp' => 11500, 'price' => 10800, 'stock' => 25],
                ],
            ],

            // Snacks & Biscuits
            [
                'vertical' => 'chips-namkeen',
                'brand' => 'Crunchy Co',
                'title' => 'Crunchy Co Classic Salted Chips',
                'description' => 'Thinly sliced, golden-fried potato chips seasoned with sea salt.',
                'highlights' => ['Extra crispy crunch', 'Made from farm potatoes', 'Zero cholesterol'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'snacks',
                'variants' => [
                    ['label' => '52 g', 'qty' => 52, 'unit' => NetQuantityUnit::Gram, 'mrp' => 2000, 'price' => 2000, 'stock' => 100],
                    ['label' => '115 g', 'qty' => 115, 'unit' => NetQuantityUnit::Gram, 'mrp' => 5000, 'price' => 4500, 'stock' => 60],
                ],
            ],
            [
                'vertical' => 'chips-namkeen',
                'brand' => 'Desi Bites',
                'title' => 'Desi Bites Aloo Bhujia',
                'description' => 'Tangy, spicy Bikaneri-style potato and gram flour sev.',
                'highlights' => ['Authentic spice blend', 'Tea-time favourite', 'Resealable pack'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'snacks',
                'variants' => [
                    ['label' => '400 g', 'qty' => 400, 'unit' => NetQuantityUnit::Gram, 'mrp' => 11000, 'price' => 9500, 'stock' => 35],
                ],
            ],
            [
                'vertical' => 'biscuits-cookies',
                'brand' => 'Bake House',
                'title' => 'Bake House Butter Cookies',
                'description' => 'Melt-in-mouth Danish-style butter cookies baked with real creamery butter.',
                'highlights' => ['Rich butter flavour', 'No artificial colours', '250 g family pack'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'snacks',
                'variants' => [
                    ['label' => '250 g', 'qty' => 250, 'unit' => NetQuantityUnit::Gram, 'mrp' => 9000, 'price' => 7500, 'stock' => 35],
                ],
            ],

            // Cold Drinks & Juices
            [
                'vertical' => 'soft-drinks',
                'brand' => 'Fizzup',
                'title' => 'Fizzup Classic Cola',
                'description' => 'Refreshing chilled sparkling cola for meals, parties, and breaks.',
                'highlights' => ['Served chilled', 'Crisp carbonation', 'Recyclable bottle'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'drinks',
                'variants' => [
                    ['label' => '750 ml', 'qty' => 750, 'unit' => NetQuantityUnit::Millilitre, 'mrp' => 4000, 'price' => 3800, 'stock' => 60],
                    ['label' => '2.25 L', 'qty' => 2.25, 'unit' => NetQuantityUnit::Litre, 'mrp' => 10000, 'price' => 9000, 'stock' => 25],
                ],
            ],
            [
                'vertical' => 'fruit-juices',
                'brand' => 'Orchard',
                'title' => 'Orchard Mixed Fruit Juice',
                'description' => '100% fruit blend of mango, guava, apple, and pineapple with no added sugar.',
                'highlights' => ['Rich in Vitamin C', 'No added preservatives', '1 L Tetra Pak'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'drinks',
                'variants' => [
                    ['label' => '1 L', 'qty' => 1, 'unit' => NetQuantityUnit::Litre, 'mrp' => 13000, 'price' => 11000, 'stock' => 30],
                ],
            ],

            // Atta, Rice, Dal & Oil
            [
                'vertical' => 'atta-flours',
                'brand' => 'Golden Field',
                'title' => 'Golden Field Chakki Whole Wheat Atta',
                'description' => 'Stone-ground MP Sharbati whole wheat flour for soft, fluffy rotis.',
                'highlights' => ['100% whole wheat', 'Zero maida', 'Stays soft for hours'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'staples',
                'variants' => [
                    ['label' => '5 kg', 'qty' => 5, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 32000, 'price' => 26500, 'stock' => 30],
                    ['label' => '10 kg', 'qty' => 10, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 62000, 'price' => 51000, 'stock' => 15],
                ],
            ],
            [
                'vertical' => 'rice',
                'brand' => 'Golden Field',
                'title' => 'Golden Field Aged Basmati Rice',
                'description' => 'Extra-long slender basmati grains aged for 18 months for aromatic biryani and pulao.',
                'highlights' => ['Extra-long slender grains', 'Fluffy & non-sticky', 'Aged 18 months'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'staples',
                'variants' => [
                    ['label' => '1 kg', 'qty' => 1, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 18000, 'price' => 14500, 'stock' => 40],
                    ['label' => '5 kg', 'qty' => 5, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 85000, 'price' => 69900, 'stock' => 20],
                ],
            ],
            [
                'vertical' => 'dal-pulses',
                'brand' => 'Golden Field',
                'title' => 'Golden Field Unpolished Toor Dal',
                'description' => 'Naturally unpolished arhar/toor dal packed with protein and authentic flavour.',
                'highlights' => ['Unpolished & chemical-free', 'Cooks fast', 'High protein'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'staples',
                'variants' => [
                    ['label' => '1 kg', 'qty' => 1, 'unit' => NetQuantityUnit::Kilogram, 'mrp' => 19000, 'price' => 16500, 'stock' => 35],
                ],
            ],
            [
                'vertical' => 'edible-oils',
                'brand' => 'Pure Press',
                'title' => 'Pure Press Kachi Ghani Mustard Oil',
                'description' => 'Cold-pressed pungent mustard oil ideal for everyday Indian tadka and frying.',
                'highlights' => ['Cold-pressed Kachi Ghani', 'Rich in Omega-3', '1 L bottle'],
                'food_mark' => FoodMark::Veg,
                'image_key' => 'staples',
                'variants' => [
                    ['label' => '1 L', 'qty' => 1, 'unit' => NetQuantityUnit::Litre, 'mrp' => 21000, 'price' => 17900, 'stock' => 25],
                ],
            ],

            // Cleaning & Household
            [
                'vertical' => 'cleaners-detergents',
                'brand' => 'Sparkle',
                'title' => 'Sparkle Lemon Dishwash Gel',
                'description' => 'Concentrated lemon-power dishwashing gel that cuts tough grease in one spoon.',
                'highlights' => ['Removes tough grease', 'Gentle on hands', 'Refreshing lemon scent'],
                'food_mark' => null,
                'image_key' => 'household',
                'variants' => [
                    ['label' => '500 ml', 'qty' => 500, 'unit' => NetQuantityUnit::Millilitre, 'mrp' => 11000, 'price' => 9900, 'stock' => 30],
                ],
            ],
            [
                'vertical' => 'tissues-kitchen-rolls',
                'brand' => 'SoftLeaf',
                'title' => 'SoftLeaf Kitchen Towel Rolls',
                'description' => '2-ply ultra-absorbent kitchen paper towels for spills and oil absorption.',
                'highlights' => ['2-ply extra absorbent', 'Food-grade virgin pulp', 'Pack of 2 rolls'],
                'food_mark' => null,
                'image_key' => 'household',
                'variants' => [
                    ['label' => '2 pack', 'qty' => 2, 'unit' => NetQuantityUnit::Pack, 'mrp' => 18000, 'price' => 14900, 'stock' => 25],
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private function ensurePlaceholderImages(): array
    {
        $configs = [
            'fresh-vegetables' => [[227, 246, 236], [30, 158, 90], 'Fresh Veg'],
            'fresh-fruits' => [[236, 253, 245], [4, 120, 87], 'Fresh Fruits'],
            'dairy' => [[243, 238, 253], [108, 43, 217], 'Dairy & Eggs'],
            'snacks' => [[253, 243, 222], [184, 117, 0], 'Snacks'],
            'drinks' => [[230, 241, 253], [31, 95, 175], 'Cold Drinks'],
            'staples' => [[248, 253, 230], [99, 126, 15], 'Atta & Rice'],
            'household' => [[251, 230, 230], [181, 52, 30], 'Household'],
        ];

        $paths = [];
        foreach ($configs as $key => [$bg, $fg, $label]) {
            $path = "products/grocery-{$key}.png";
            if (! Storage::disk('public')->exists($path)) {
                $im = imagecreatetruecolor(600, 600);
                $bgCol = imagecolorallocate($im, $bg[0], $bg[1], $bg[2]);
                $fgCol = imagecolorallocate($im, $fg[0], $fg[1], $fg[2]);
                $ringCol = imagecolorallocatealpha($im, $fg[0], $fg[1], $fg[2], 105);
                if ($bgCol === false || $fgCol === false || $ringCol === false) {
                    // GD could not make the colours: skip this placeholder, the product shows without a picture
                    imagedestroy($im);

                    continue;
                }
                imagefilledrectangle($im, 0, 0, 599, 599, $bgCol);
                imagefilledellipse($im, 300, 260, 240, 240, $ringCol);
                imagestring($im, 5, (int) (300 - strlen($label) * 4.5), 252, $label, $fgCol);
                $brand = 'WaahShop Fresh';
                imagestring($im, 4, (int) (300 - strlen($brand) * 4), 410, $brand, $fgCol);
                ob_start();
                imagepng($im);
                $png = (string) ob_get_clean();
                imagedestroy($im);
                Storage::disk('public')->put($path, $png);
            }
            $paths[$key] = $path;
        }

        return $paths;
    }
}

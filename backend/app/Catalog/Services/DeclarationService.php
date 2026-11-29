<?php

namespace App\Catalog\Services;

use App\Catalog\Models\SellerProductDeclaration;
use App\Catalog\Support\Countries;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductQcStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Services\ProductBuyBoxService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sellers' declarations (docs/prompts/product-declarations.md): checks them, saves them, and says whether a seller has
 * declared a product. A saved declaration takes effect at once, with no QC.
 */
class DeclarationService
{
    public function find(SellerProfile $seller, Product $product): ?SellerProductDeclaration
    {
        return SellerProductDeclaration::query()
            ->where('seller_profile_id', $seller->id)
            ->where('product_id', $product->id)
            ->first();
    }

    /**
     * The seller's most recent declaration for a product they have submitted (drafts don't count), other than $except.
     */
    /** True when the text holds a placeholder email such as name@seller.invalid (never a real inbox) */
    public static function isPlaceholderEmail(string $text): bool
    {
        return preg_match('/@[^\s,;]*\.invalid\b/i', $text) === 1;
    }

    public function lastSubmitted(SellerProfile $seller, ?Product $except = null): ?SellerProductDeclaration
    {
        return SellerProductDeclaration::query()
            ->where('seller_profile_id', $seller->id)
            ->when($except, fn ($q) => $q->where('product_id', '!=', $except->id))
            ->whereHas('product', fn ($q) => $q->where('qc_status', '!=', ProductQcStatus::Draft))
            ->latest('declared_at')
            ->latest('id')
            ->first();
    }

    /**
     * Complete means a saved declaration, with the relevant licences when the product's category needs one (a category can
     * start needing it after the seller declared).
     */
    public function isComplete(SellerProfile $seller, Product $product): bool
    {
        return Product::query()->whereKey($product->id)->declaredBy($seller->id)->exists();
    }

    /**
     * Whether the date has passed from which undeclared listings can no longer be sold.
     */
    public function enforced(): bool
    {
        $from = config('catalog.declarations_required_from');

        if (blank($from)) {
            return false;
        }

        $timezone = (string) config('app.display_timezone', 'Asia/Kolkata');

        return now()->gte(Carbon::parse((string) $from, $timezone)->startOfDay());
    }

    /**
     * Whether any offer rows would be live (rows from the variant offer forms).
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     */
    public function anyActive(array $rows): bool
    {
        foreach ($rows as $row) {
            $status = $row['status'] ?? ListingStatus::Active->value;
            $status = $status instanceof ListingStatus ? $status : ListingStatus::tryFrom((string) $status);

            if ($status === ListingStatus::Active) {
                return true;
            }
        }

        return false;
    }

    /**
     * Countries of origin among the given products, as country code => number of products. A product sold by sellers
     * from two countries counts once for each.
     *
     * @param  Builder<Product>  $products
     * @return array<string, int>
     */
    public function countryCounts(Builder $products): array
    {
        return SellerProductDeclaration::query()
            ->onSale()
            ->whereIn('product_id', (clone $products)->select('products.id'))
            ->selectRaw('country_of_origin, COUNT(DISTINCT product_id) AS total')
            ->groupBy('country_of_origin')
            ->toBase()
            ->pluck('total', 'country_of_origin')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * What the product page shows for the listing on it. Anything not given yet is left out.
     *
     * @return list<array{label: string, value: string}>
     */
    public function productInfo(Product $product, ?Listing $listing): array
    {
        $declaration = $listing ? $this->find($listing->sellerProfile, $product) : null;
        $mrp = $listing ? (int) $listing->mrp : (int) $product->buy_box_mrp;
        $line = fn (?string $name, ?string $address): ?string => filled($name) ? collect([$name, $address])->filter()->join(', ') : null;

        $values = [
            'Generic name' => $product->generic_name,
            'Net quantity' => $product->netQuantityLabel(),
            'MRP (inclusive of all taxes)' => $mrp > 0 ? '₹'.number_format($mrp / 100, 2) : null,
            'Unit sale price' => $mrp > 0 ? NetQuantityUnit::unitSalePrice($mrp, $product->net_quantity, $product->net_quantity_unit) : null,
            'Country of origin' => Countries::name($declaration?->country_of_origin),
            'Manufacturer' => $line($declaration?->manufacturer_name, $declaration?->manufacturer_address),
            'Packer' => $line($declaration?->packer_name, $declaration?->packer_address),
            'Importer' => $line($declaration?->importer_name, $declaration?->importer_address),
            // Customers complain to the marketplace, never to the seller directly: the seller's declared consumer
            // care stays on record (order snapshot, admin QC) but is not public
            'Consumer care' => $listing ? $this->marketplaceConsumerCare() : null,
        ];

        $rows = [];
        foreach ($values as $label => $value) {
            if (filled($value)) {
                $rows[] = ['label' => $label, 'value' => $value];
            }
        }

        return $rows;
    }

    /**
     * The marketplace's support contact, shown as consumer care on every product page.
     */
    public function marketplaceConsumerCare(): string
    {
        $email = brand_support_email();

        return brand_name().' customer support'.(filled($email) ? ", Email: {$email}" : ', through Help & Support on this site');
    }

    /**
     * What was declared when an order is placed, kept on the order item so a later complaint can be checked against
     * it. A seller changing the declaration afterwards does not touch this copy.
     *
     * @return array<string, string|null>
     */
    public function snapshot(SellerProfile $seller, Product $product): array
    {
        $declaration = $this->find($seller, $product);

        return [
            'generic_name' => $product->generic_name,
            'net_quantity' => $product->netQuantityLabel(),
            'country_of_origin' => $declaration?->country_of_origin,
            'manufacturer_name' => $declaration?->manufacturer_name,
            'manufacturer_address' => $declaration?->manufacturer_address,
            'packer_name' => $declaration?->packer_name,
            'packer_address' => $declaration?->packer_address,
            'importer_name' => $declaration?->importer_name,
            'importer_address' => $declaration?->importer_address,
            'consumer_care' => $declaration?->consumer_care,
            'bis_licence' => $declaration?->bis_licence,
            'fssai_licence' => $declaration?->fssai_licence,
            'declared_at' => $declaration?->declared_at->toIso8601String(),
        ];
    }

    /**
     * Check and save a seller's declaration for a product. The seller confirms it on every save.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException keyed "declaration.{field}"
     */
    public function save(SellerProfile $seller, Product $product, array $data): SellerProductDeclaration
    {
        $country = strtoupper(trim((string) ($data['country_of_origin'] ?? '')));
        $data['country_of_origin'] = $country;
        $hasPacker = (bool) ($data['has_packer'] ?? false);
        $imported = $country !== '' && Countries::isImported($country);
        $needsBis = (bool) $product->vertical?->requires_bis;

        $needsFssai = (bool) $product->vertical?->requires_fssai;
        $data['fssai_licence'] = isset($data['fssai_licence']) && is_string($data['fssai_licence'])
            ? trim($data['fssai_licence']) : ($data['fssai_licence'] ?? null);

        $text = ['required', 'string'];

        $checked = Validator::make(['declaration' => $data], [
            'declaration.country_of_origin' => ['required', Rule::in(Countries::codes())],
            'declaration.manufacturer_name' => [...$text, 'min:2', 'max:150'],
            'declaration.manufacturer_address' => [...$text, 'min:10', 'max:500'],
            'declaration.packer_name' => [Rule::requiredIf($hasPacker), 'nullable', 'string', 'min:2', 'max:150'],
            'declaration.packer_address' => [Rule::requiredIf($hasPacker), 'nullable', 'string', 'min:10', 'max:500'],
            'declaration.importer_name' => [Rule::requiredIf($imported), 'nullable', 'string', 'min:2', 'max:150'],
            'declaration.importer_address' => [Rule::requiredIf($imported), 'nullable', 'string', 'min:10', 'max:500'],
            'declaration.consumer_care' => [...$text, 'min:10', 'max:500', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && self::isPlaceholderEmail($value)) {
                    $fail('Use your real support email in consumer care (this one is a placeholder).');
                }
            }],
            'declaration.bis_licence' => [Rule::requiredIf($needsBis), 'nullable', 'string', 'min:4', 'max:60'],
            'declaration.fssai_licence' => [Rule::requiredIf($needsFssai), 'nullable', 'string', 'regex:/^[0-9]{14}$/D'],
            'declaration.confirmed' => ['accepted'],
        ], [
            'declaration.confirmed.accepted' => 'Tick this to confirm the details match the packaging and are true.',
            'declaration.country_of_origin.in' => 'Choose the country of origin from the list.',
        ], [
            'declaration.country_of_origin' => 'country of origin',
            'declaration.manufacturer_name' => 'manufacturer name',
            'declaration.manufacturer_address' => 'manufacturer address',
            'declaration.packer_name' => 'packer name',
            'declaration.packer_address' => 'packer address',
            'declaration.importer_name' => 'importer name',
            'declaration.importer_address' => 'importer address',
            'declaration.consumer_care' => 'consumer care details',
            'declaration.bis_licence' => 'BIS licence number',
            'declaration.fssai_licence' => 'FSSAI licence number',
        ])->validate();

        $values = (array) $checked['declaration'];
        $clean = fn (string $field): ?string => filled($values[$field] ?? null) ? trim(strip_tags((string) $values[$field])) : null;

        $declaration = SellerProductDeclaration::updateOrCreate(
            ['seller_profile_id' => $seller->id, 'product_id' => $product->id],
            [
                'country_of_origin' => $country,
                'manufacturer_name' => (string) $clean('manufacturer_name'),
                'manufacturer_address' => (string) $clean('manufacturer_address'),
                'packer_name' => $hasPacker ? $clean('packer_name') : null,
                'packer_address' => $hasPacker ? $clean('packer_address') : null,
                'importer_name' => $imported ? $clean('importer_name') : null,
                'importer_address' => $imported ? $clean('importer_address') : null,
                'consumer_care' => (string) $clean('consumer_care'),
                'bis_licence' => $clean('bis_licence'),
                'fssai_licence' => $needsFssai ? $clean('fssai_licence') : null,
                'declared_at' => now(),
            ],
        );

        // Refreshing also reindexes the product for search, and lets a held-back listing back into the buy box
        app(ProductBuyBoxService::class)->refresh($product);

        return $declaration;
    }
}

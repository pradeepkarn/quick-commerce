<?php

namespace App\Catalog\Support;

use App\Catalog\PhotoRead\PackReadService;
use App\Catalog\Services\DeclarationService;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The seller's declaration form on the add product wizard, quick sell and edit product. DeclarationService checks and
 * saves it; resources/views/components/declaration-form draws it.
 */
trait EditsDeclaration
{
    /** @var array{country_of_origin: string, manufacturer_name: string, manufacturer_address: string, has_packer: bool, packer_name: string, packer_address: string, importer_name: string, importer_address: string, consumer_care: string, bis_licence: string, fssai_licence: string, confirmed: bool} */
    public array $declaration = [
        'country_of_origin' => '',
        'manufacturer_name' => '',
        'manufacturer_address' => '',
        'has_packer' => false,
        'packer_name' => '',
        'packer_address' => '',
        'importer_name' => '',
        'importer_address' => '',
        'consumer_care' => '',
        'bis_licence' => '',
        'fssai_licence' => '',
        'confirmed' => false,
    ];

    /**
     * Load what this seller declared for the product before. The tick stays off: it is given on every save.
     */
    protected function fillDeclaration(Product $product, bool $startFromLast = false): void
    {
        $saved = app(DeclarationService::class)->find($this->declaringSeller(), $product);

        if (! $saved && $startFromLast) {
            $this->startDeclarationFromLast($product);
            $this->fillDeclarationFromPack($product);

            return;
        }

        $this->declaration = [
            'country_of_origin' => $saved->country_of_origin ?? '',
            'manufacturer_name' => $saved->manufacturer_name ?? '',
            'manufacturer_address' => $saved->manufacturer_address ?? '',
            'has_packer' => filled($saved?->packer_name),
            'packer_name' => $saved->packer_name ?? '',
            'packer_address' => $saved->packer_address ?? '',
            'importer_name' => $saved->importer_name ?? '',
            'importer_address' => $saved->importer_address ?? '',
            'consumer_care' => $saved->consumer_care ?? '',
            'bis_licence' => $saved->bis_licence ?? '',
            'fssai_licence' => $saved->fssai_licence ?? '',
            'confirmed' => false,
        ];
        if (! $saved) {
            $this->fillDeclarationFromPack($product);
        }
    }

    /**
     * Start a product with no declaration yet from the one the seller gave last for a submitted product, as most
     * sellers declare the same maker and consumer care every time. With none, consumer care comes from the store's
     * support phone and email. The BIS licence belongs to one product, so it is never copied. The tick stays off, so
     * the seller still checks the details against the packaging.
     */
    protected function startDeclarationFromLast(?Product $except = null): void
    {
        $last = app(DeclarationService::class)->lastSubmitted($this->declaringSeller(), $except);
        $seller = $this->declaringSeller();

        // The store's support email, or the account email when that is missing or a placeholder (".invalid")
        $email = collect([$seller->support_email, $seller->user?->email])
            ->first(fn ($e) => filled($e) && ! DeclarationService::isPlaceholderEmail((string) $e));
        $supportContact = collect([
            filled($seller->support_phone) ? "Phone: {$seller->support_phone}" : null,
            $email ? "Email: {$email}" : null,
        ])->filter()->join(', ');
        // A consumer care copied from the last product is used only when it holds no placeholder email
        $lastCare = $last?->consumer_care;
        if (filled($lastCare) && DeclarationService::isPlaceholderEmail((string) $lastCare)) {
            $lastCare = null;
        }

        $this->declaration = [
            'country_of_origin' => $last->country_of_origin ?? '',
            'manufacturer_name' => $last->manufacturer_name ?? '',
            'manufacturer_address' => $last->manufacturer_address ?? '',
            'has_packer' => filled($last?->packer_name),
            'packer_name' => $last->packer_name ?? '',
            'packer_address' => $last->packer_address ?? '',
            'importer_name' => $last->importer_name ?? '',
            'importer_address' => $last->importer_address ?? '',
            'consumer_care' => $lastCare ?? $supportContact,
            'bis_licence' => '',
            'fssai_licence' => '',
            'confirmed' => false,
        ];
    }

    /**
     * Snap to add: a product made from pack photos starts its declaration from what the pack says (origin, maker,
     * packer, FSSAI number). The seller still checks it and ticks to confirm.
     */
    protected function fillDeclarationFromPack(Product $product): void
    {
        $read = app(PackReadService::class)->readForProduct($this->declaringSeller(), $product);
        if ($read === null) {
            return;
        }

        $map = [
            'country_of_origin' => 'countryOfOrigin',
            'manufacturer_name' => 'manufacturerName',
            'manufacturer_address' => 'manufacturerAddress',
            'packer_name' => 'packerName',
            'packer_address' => 'packerAddress',
            'fssai_licence' => 'fssaiLicence',
        ];
        foreach ($map as $key => $field) {
            $value = $read->field($field);
            if ($value !== null) {
                $this->declaration[$key] = $value;
            }
        }
        if ($read->field('packerName') !== null) {
            $this->declaration['has_packer'] = true;
        }
    }

    /**
     * Fill the manufacturer or packer with the seller's own business name and pickup address.
     */
    public function useBusinessDetails(string $role = 'manufacturer'): void
    {
        $role = $role === 'packer' ? 'packer' : 'manufacturer';
        $seller = $this->declaringSeller();

        $this->declaration["{$role}_name"] = $seller->legal_name ?: $seller->store_name;
        $this->declaration["{$role}_address"] = collect([
            $seller->pickup_address_line1,
            $seller->pickup_address_line2,
            $seller->pickup_city,
            $seller->pickup_state,
            $seller->pickup_postal_code,
        ])->filter()->join(', ');
    }

    /**
     * @throws ValidationException keyed "declaration.{field}"
     */
    protected function saveDeclaration(Product $product): void
    {
        app(DeclarationService::class)->save($this->declaringSeller(), $product, $this->declaration);
    }

    private function declaringSeller(): SellerProfile
    {
        /** @var SellerProfile */
        return Auth::user()->sellerProfile;
    }
}

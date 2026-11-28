<?php

namespace App\CatalogImport\DTOs;

/**
 * One sellable product as a source site describes it, already converted to this project's units:
 * money in paise, weight in kg, dimensions in cm. Each source maps its own fields onto this shape.
 */
readonly class SourceProduct
{
    /**
     * @param  list<string>  $categoryIds  source category ids, most specific last is not required
     * @param  list<string>  $highlights
     * @param  array{length: float, width: float, height: float}|null  $dimensionsCm
     * @param  list<SourceImage>  $images
     * @param  array{fields: list<array<string, mixed>>}|null  $personalisation  details a made-to-order product asks the customer for
     */
    public function __construct(
        public string $externalId,
        public string $sku,
        public string $title,
        public ?string $description,
        public array $highlights,
        public string $sellerId,
        public ?string $brandId,
        public array $categoryIds,
        public int $mrpPaise,
        public int $pricePaise,
        public ?int $stock,
        public ?float $weightKg,
        public ?array $dimensionsCm,
        public ?string $hsn,
        public ?float $gstRate,
        public ?string $barcode,
        public bool $isActive,
        public array $images,
        public ?array $personalisation = null,
    ) {}
}

<?php

namespace App\CatalogImport\Contracts;

use App\CatalogImport\DTOs\SourceBrand;
use App\CatalogImport\DTOs\SourceCategory;
use App\CatalogImport\DTOs\SourceImage;
use App\CatalogImport\DTOs\SourceProduct;
use App\CatalogImport\DTOs\SourceSeller;

/**
 * A site whose catalog can be imported. Each site gets one implementation that reads its own storage
 * (a database, files, an API) and returns these shapes; the importer does the rest the same way for all.
 */
interface CatalogSource
{
    /**
     * Short stable name, e.g. "originitems": imported records are remembered under it.
     */
    public function key(): string;

    /**
     * @return iterable<SourceSeller>
     */
    public function sellers(): iterable;

    /**
     * @return iterable<SourceBrand>
     */
    public function brands(): iterable;

    /**
     * Every category, parents included, so the tree can be rebuilt.
     *
     * @return iterable<SourceCategory>
     */
    public function categories(): iterable;

    /**
     * @return iterable<SourceProduct>
     */
    public function products(): iterable;

    /**
     * Whether the image can be fetched, without downloading it (used by dry runs).
     */
    public function imageAvailable(SourceImage $image): bool;

    /**
     * The image file's bytes, or null when it cannot be found.
     */
    public function imageContents(SourceImage $image): ?string;
}

<?php

namespace App\CatalogImport\DTOs;

readonly class SourceImage
{
    /**
     * @param  string  $path  where the source keeps it: a path relative to its upload root, or a full URL
     */
    public function __construct(
        public string $externalId,
        public string $path,
        public bool $isPrimary,
        public int $position,
    ) {}
}

<?php

namespace App\CatalogImport\DTOs;

readonly class SourceBrand
{
    public function __construct(
        public string $externalId,
        public string $name,
    ) {}
}

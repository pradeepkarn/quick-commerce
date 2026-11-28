<?php

namespace App\CatalogImport\DTOs;

readonly class SourceSeller
{
    public function __construct(
        public string $externalId,
        public string $name,
    ) {}
}

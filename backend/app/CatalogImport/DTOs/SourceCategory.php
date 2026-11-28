<?php

namespace App\CatalogImport\DTOs;

readonly class SourceCategory
{
    public function __construct(
        public string $externalId,
        public string $name,
        public ?string $parentId,
    ) {}
}

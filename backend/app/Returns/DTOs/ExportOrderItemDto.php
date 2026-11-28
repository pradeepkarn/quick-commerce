<?php

namespace App\Returns\DTOs;

/**
 * An order item as Returns' exports show it.
 */
final readonly class ExportOrderItemDto
{
    public function __construct(
        public int $orderItemId,
        public string $sku,
        public string $title,
        public ?string $variantTitle,
    ) {}
}

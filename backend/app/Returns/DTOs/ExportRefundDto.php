<?php

namespace App\Returns\DTOs;

use Carbon\CarbonInterface;

/**
 * A customer refund as Returns' exports show it.
 */
final readonly class ExportRefundDto
{
    public function __construct(
        public string $refundId,
        public int $amountPaise,
        public string $status,
        public ?CarbonInterface $paidAt,
    ) {}
}

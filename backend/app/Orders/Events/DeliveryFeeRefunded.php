<?php

namespace App\Orders\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A refund gave the customer the package's delivery charge back (docs/prompts/delivery-charges.md), so the seller's
 * credit for it is reversed. Fired inside the refund's transaction.
 */
class DeliveryFeeRefunded
{
    use Dispatchable;

    public function __construct(
        public string $sellerOrderId,
        public string $refundId,
        public int $amountPaise,
        /** The whole package was cancelled: its settlement is voided, which reverses the credit anyway */
        public bool $cancellation = false,
    ) {}
}

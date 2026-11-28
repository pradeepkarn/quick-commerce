<?php

namespace App\Settlements\Listeners;

use App\Orders\Events\DeliveryFeeRefunded;
use App\Settlements\Contracts\SettlementServiceInterface;

/**
 * The customer got the delivery charge back, so the seller's credit for it goes (docs/prompts/delivery-charges.md).
 * Runs inside the refund's transaction.
 */
class ReverseDeliveryChargeOnRefund
{
    public function __construct(
        protected SettlementServiceInterface $settlementService,
    ) {}

    public function handle(DeliveryFeeRefunded $event): void
    {
        $this->settlementService->reverseDeliveryCharge($event->sellerOrderId, $event->refundId, $event->cancellation);
    }
}

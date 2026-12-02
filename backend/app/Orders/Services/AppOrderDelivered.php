<?php

namespace App\Orders\Services;

use App\Models\CustomerOrder;
use App\Settlements\Services\AppOrderSettlementService;
use Throwable;

/**
 * What happens once an app order is delivered, whoever marked it (rider, seller or admin): each seller's share of the
 * goods goes into their settlement (paid out with the weekly payouts), and the GST invoices are issued.
 *
 * A failure here must not undo the delivery; it is reported, and settlements:settle-app-orders (hourly) tries again.
 */
class AppOrderDelivered
{
    public function __construct(
        private readonly AppOrderSettlementService $settlements,
        private readonly AppOrderInvoiceService $invoices,
    ) {}

    public function handle(CustomerOrder $order): void
    {
        if ($order->status !== 'delivered') {
            return;
        }

        try {
            $this->settlements->settleDelivered($order);
        } catch (Throwable $e) {
            report($e);
        }

        // Each seller's invoice for the goods, and the platform's for its fees
        try {
            $this->invoices->issueForDelivered($order);
        } catch (Throwable $e) {
            report($e);
        }
    }
}

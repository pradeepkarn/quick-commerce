<?php

namespace App\Orders\Services;

use App\Orders\Data\SellerPickupSnapshot;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\SellerOrder;
use App\Services\AdminActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * The admin's safety valve for one package (docs/prompts/seller-snapshot.md): collect it from a different pickup
 * address than the one saved when it was ordered, for example when the seller moved and took the stock along.
 * Only the pickup address changes; the invoice keeps the seller as they were when the order was placed.
 */
class SellerOrderPickupService
{
    /**
     * Statuses a package can still be re-pointed in: not yet handed to a courier.
     */
    public const CHANGEABLE = [SellerOrderStatus::Placed, SellerOrderStatus::Confirmed, SellerOrderStatus::Packed];

    public function canChange(SellerOrder $sellerOrder): bool
    {
        return in_array($sellerOrder->status, self::CHANGEABLE, true);
    }

    /**
     * @throws DomainException when the package has left, or the new address is in another state (another GSTIN)
     */
    public function change(SellerOrder $sellerOrder, SellerPickupSnapshot $pickup, string $reason): void
    {
        if (! $this->canChange($sellerOrder)) {
            throw new DomainException('This package has already been handed to the courier, so its pickup address can no longer change.');
        }

        $snapshot = $sellerOrder->sellerSnapshot();
        $old = $snapshot->pickup;

        // A pickup in another state would need that state's GSTIN: a different seller account, not a new address
        if (mb_strtolower(trim($old->state)) !== mb_strtolower(trim($pickup->state))) {
            throw new DomainException("The new pickup address must be in {$old->state}, the state of the GSTIN on this order.");
        }

        if ($old->fingerprint() === $pickup->fingerprint()) {
            return;
        }

        DB::transaction(function () use ($sellerOrder, $snapshot, $pickup) {
            // The invoice keeps the seller as they were when the order was placed, whatever happens to the pickup
            $invoiceSupplier = $sellerOrder->invoice_supplier ?? $snapshot->supplier();

            $sellerOrder->update([
                ...SellerOrder::sellerColumns($snapshot->withPickup($pickup)),
                'invoice_supplier' => $invoiceSupplier,
            ]);
        });

        AdminActivityLogger::log('order.pickup_changed', $sellerOrder, [
            'seller_order_id' => $sellerOrder->id,
            'old' => $old->oneLine(),
            'new' => $pickup->oneLine(),
            'reason' => $reason,
        ]);
    }
}

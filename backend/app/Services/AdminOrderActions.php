<?php

namespace App\Services;

use App\Models\Admin;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\OrderStatusHistory;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Shipping\Contracts\ShipmentLookupInterface;
use App\Shipping\Contracts\ShipmentServiceInterface;
use App\Shipping\Enums\ShipmentStatus;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Admin order actions (docs/prompts/order-admin-actions.md): cancel at any stage, mark as a test order, archive and
 * restore. Test and archived orders are hidden from everyone but admin (App\Shared\Concerns\ExcludesHiddenOrders).
 * App-level because it uses Orders, Shipping and Settlements together.
 */
class AdminOrderActions
{
    public const STATE_TEST = 'test';

    public const STATE_ARCHIVED = 'archived';

    /** How a paid online order's money goes back when admin cancels it. */
    public const REFUND_GATEWAY = 'gateway';

    public const REFUND_OUTSIDE = 'outside';

    public const REFUND_NONE = 'none';

    public function __construct(
        private readonly OrderService $orders,
        private readonly ShipmentServiceInterface $shipments,
        private readonly ShipmentLookupInterface $shipmentLookup,
    ) {}

    /**
     * Cancels every package still open, at any stage. Returns warnings to show (e.g. a courier that refused to cancel).
     *
     * @return list<string>
     */
    public function cancel(Order $order, Admin $admin, string $reason, string $refund = self::REFUND_GATEWAY): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Give a reason for cancelling the order.');
        }
        if (! in_array($refund, [self::REFUND_GATEWAY, self::REFUND_OUTSIDE, self::REFUND_NONE], true)) {
            throw new DomainException('Choose how the payment is refunded.');
        }

        $warnings = [];
        $paidOnline = $order->payment_method === PaymentMethod::Online && $order->payment_status === PaymentStatus::Completed;
        $sellerOrders = SellerOrder::includingHiddenOrders()->with('items.variant', 'order')->where('order_id', $order->id)->get();

        foreach ($sellerOrders as $sellerOrder) {
            if ($sellerOrder->status === SellerOrderStatus::Cancelled) {
                continue;
            }

            $warnings = [...$warnings, ...$this->cancelCourier($sellerOrder, $admin, $reason)];
            if (in_array($sellerOrder->status, [SellerOrderStatus::Shipped, SellerOrderStatus::Delivered, SellerOrderStatus::PartiallyDelivered], true)) {
                $warnings[] = 'The parcel from '.$sellerOrder->sellerSnapshot()->storeName.' has left the seller. Arrange its return with the courier.';
            }

            $note = $reason.($paidOnline ? match ($refund) {
                self::REFUND_OUTSIDE => ' (refunded outside the site)',
                self::REFUND_NONE => ' (no refund: test payment)',
                default => '',
            } : '');

            $this->orders->cancelSellerOrder($sellerOrder->fresh(['items.variant', 'order']) ?? $sellerOrder, 'admin', (int) $admin->id, $note, $refund === self::REFUND_GATEWAY);
        }

        return $warnings;
    }

    /**
     * Cancels it (no refund, no emails) and hides it as a test order.
     *
     * @return list<string>
     */
    public function markAsTest(Order $order, Admin $admin, string $reason): array
    {
        $warnings = $this->cancel($order, $admin, $reason !== '' ? $reason : 'Test order', self::REFUND_NONE);
        $this->setState($order, $admin, self::STATE_TEST, $reason);

        return $warnings;
    }

    public function archive(Order $order, Admin $admin, string $reason): void
    {
        $this->setState($order, $admin, self::STATE_ARCHIVED, $reason);
    }

    public function restore(Order $order, Admin $admin): void
    {
        $this->setState($order, $admin, null, 'Restored');
    }

    protected function setState(Order $order, Admin $admin, ?string $state, string $reason): void
    {
        DB::transaction(function () use ($order, $admin, $state, $reason) {
            Order::includingHiddenOrders()->whereKey($order->id)->update([
                'admin_state' => $state,
                'admin_state_reason' => $state ? (trim($reason) ?: null) : null,
                'admin_state_at' => $state ? now() : null,
                'admin_state_by' => $state ? $admin->id : null,
            ]);
            SellerOrder::includingHiddenOrders()->where('order_id', $order->id)->update(['admin_state' => $state]);

            // On the order's own history, where admin reads it
            foreach (SellerOrder::includingHiddenOrders()->where('order_id', $order->id)->get() as $sellerOrder) {
                OrderStatusHistory::create([
                    'seller_order_id' => $sellerOrder->id,
                    'from_status' => $sellerOrder->status->value,
                    'to_status' => $sellerOrder->status->value,
                    'changed_by_type' => 'admin',
                    'changed_by_id' => $admin->id,
                    'reason' => match ($state) {
                        self::STATE_TEST => 'Marked as a test order',
                        self::STATE_ARCHIVED => 'Archived',
                        default => 'Restored',
                    }.(trim($reason) !== '' && $state ? ': '.trim($reason) : ''),
                    'created_at' => now(),
                ]);
            }
        });

        AdminActivityLogger::log(match ($state) {
            self::STATE_TEST => 'order.marked_test',
            self::STATE_ARCHIVED => 'order.archived',
            default => 'order.restored',
        }, null, ['order_number' => $order->order_number, 'reason' => $reason], $admin);
    }

    /**
     * Cancels the package's active courier bookings. A courier that refuses (already picked up) only gives a warning.
     *
     * @return list<string>
     */
    protected function cancelCourier(SellerOrder $sellerOrder, Admin $admin, string $reason): array
    {
        $warnings = [];
        $active = array_filter(
            $this->shipmentLookup->getShipmentsForSellerOrder((string) $sellerOrder->id),
            fn ($shipment) => ! in_array($shipment->status, [ShipmentStatus::Cancelled, ShipmentStatus::Delivered, ShipmentStatus::RtoDelivered], true),
        );

        foreach ($active as $shipment) {
            try {
                $this->shipments->cancelShipment((string) $shipment->id, 'admin', (int) $admin->id, 'Order cancelled by admin: '.$reason);
            } catch (Throwable $e) {
                report($e);
                $warnings[] = 'The courier booking '.($shipment->awb ?: $shipment->id).' could not be cancelled ('.$e->getMessage().'). Cancel it with the courier.';
            }
        }

        return $warnings;
    }
}

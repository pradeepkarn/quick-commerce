<?php

namespace App\Orders\Services;

use App\Delivery\DeliveryDispatcher;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * What the admin team can do to an app order from Admin -> Orders: move it along, send a rider, or cancel it.
 * Refunds after delivery are AppOrderItemRefunds.
 */
class AppOrderAdminActions
{
    public const FLOW = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned', 'picked_up', 'arriving', 'delivered'];

    public const LABELS = [
        'placed' => 'Order placed',
        'accepted' => 'Accepted by store',
        'picking' => 'Packing your order',
        'packed' => 'Packed & ready',
        'rider_assigned' => 'Rider assigned',
        'picked_up' => 'Out for delivery',
        'arriving' => 'Arriving soon',
        'delivered' => 'Delivered',
    ];

    public const CANCEL_REASONS = [
        'out_of_stock' => 'Items out of stock at the store',
        'store_closed' => 'Store closed or unable to pack',
        'no_rider' => 'No rider available',
        'customer_request' => 'Customer asked to cancel',
        'address_issue' => 'Address not serviceable or unreachable',
        'suspected_fraud' => 'Suspected fraud',
        'other' => 'Other',
    ];

    public function __construct(
        private readonly AppOrderCancellation $cancellation,
        private readonly AppOrderDelivered $delivered,
        private readonly DeliveryDispatcher $dispatcher,
    ) {}

    public static function nextStatus(string $current): ?string
    {
        $index = array_search($current, self::FLOW, true);

        return $index === false || $index + 1 >= count(self::FLOW) ? null : self::FLOW[$index + 1];
    }

    /**
     * Move the order one step. Delivered settles the sellers and issues the GST invoices, as when the rider delivers.
     *
     * @throws DomainException when it cannot move (already delivered, cancelled, or moved by someone else)
     */
    public function advance(CustomerOrder $order, string $expectedStatus): CustomerOrder
    {
        $order = DB::transaction(function () use ($order, $expectedStatus): CustomerOrder {
            /** @var CustomerOrder $locked */
            $locked = CustomerOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== $expectedStatus) {
                throw new DomainException('The order has changed since you opened it. Check it and try again.');
            }
            $next = self::nextStatus($locked->status);
            if ($next === null) {
                throw new DomainException('This order cannot move any further.');
            }

            $this->addStep($locked, $next);
            $delivery = CustomerOrderDelivery::query()->where('customer_order_id', $locked->id)->first();
            if (in_array($next, ['picked_up', 'arriving', 'delivered'], true) && $delivery !== null) {
                $delivery->forceFill(array_filter([
                    'status' => $next,
                    'picked_up_at' => $next === 'picked_up' ? now() : null,
                    'delivered_at' => $next === 'delivered' ? now() : null,
                ]))->save();
            }
            if ($next === 'delivered') {
                $locked->delivered_at = now();
                if ($locked->payment_method === 'cod' && $locked->payment_status === 'pending') {
                    $locked->payment_status = 'paid';
                }
            }
            $locked->save();

            return $locked;
        });

        $this->delivered->handle($order);

        return $order;
    }

    /**
     * Send the order with one of our riders ("rider:{id}") or Shadowfax ("shadowfax").
     *
     * @throws DomainException
     */
    public function assignDelivery(CustomerOrder $order, string $choice): CustomerOrder
    {
        if (in_array($order->status, ['picked_up', 'arriving', 'delivered', 'cancelled', 'refunded'], true)) {
            throw new DomainException('A rider can only be assigned before pickup.');
        }

        if ($choice === 'shadowfax') {
            $this->dispatcher->dispatch($order, 'shadowfax');
        } elseif (str_starts_with($choice, 'rider:')) {
            $rider = Rider::query()->where('is_active', true)->find((int) substr($choice, 6));
            if ($rider === null) {
                throw new DomainException('That rider is not active.');
            }
            $this->dispatcher->dispatch($order, 'own_rider', $rider);
        } else {
            throw new DomainException('Choose a rider or Shadowfax.');
        }

        $order->refresh();
        if (in_array($order->status, ['placed', 'accepted', 'picking', 'packed'], true)) {
            $this->addStep($order, 'rider_assigned');
            $order->save();
        }

        return $order;
    }

    /**
     * Cancel before pickup: stock and any coupon go back, and an online payment is refunded in full.
     *
     * @throws DomainException
     */
    public function cancel(CustomerOrder $order, string $reasonCode, ?string $note): CustomerOrder
    {
        if (! array_key_exists($reasonCode, self::CANCEL_REASONS)) {
            throw new DomainException('Choose why the order is cancelled.');
        }

        $cancelled = $this->cancellation->cancel($order, $reasonCode, $note, AppOrderCancellation::ADMIN_CANCELLABLE);
        if ($cancelled === null) {
            throw new DomainException('This order can no longer be cancelled: it has left the store. Refund items after delivery instead.');
        }

        return $cancelled;
    }

    private function addStep(CustomerOrder $order, string $status): void
    {
        $timeline = (array) $order->timeline;
        $timeline[] = ['status' => $status, 'label' => self::LABELS[$status] ?? ucfirst($status), 'at' => now()->toIso8601String()];
        $order->status = $status;
        $order->timeline = $timeline;
    }
}

<?php

namespace App\Orders\Services;

use App\Delivery\DeliveryDispatcher;
use App\Models\CustomerOrder;
use App\Models\Rider;
use DomainException;

/**
 * What the admin team can do to an app order from Admin -> Orders: move it along, send a rider, or cancel it.
 * Refunds after delivery are AppOrderItemRefunds.
 */
class AppOrderAdminActions
{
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
        private readonly OrderStateMachine $stateMachine,
        private readonly DeliveryDispatcher $dispatcher,
    ) {}

    public static function nextStatus(string $current): ?string
    {
        return OrderStateMachine::nextForActor($current, OrderStateMachine::ACTOR_ADMIN);
    }

    /**
     * Move the order one step. Delivered settles the sellers and issues the GST invoices, as when the rider delivers.
     *
     * @throws DomainException when it cannot move (already delivered, cancelled, or moved by someone else)
     */
    public function advance(CustomerOrder $order, string $expectedStatus): CustomerOrder
    {
        $next = self::nextStatus($expectedStatus);
        if ($next === null) {
            throw new DomainException('This order cannot move any further.');
        }

        return $this->stateMachine->transition($order, $next, OrderStateMachine::ACTOR_ADMIN, [
            'expected_status' => $expectedStatus,
        ]);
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
        if ($order->status === 'placed' && $order->payment_method !== 'cod') {
            throw new DomainException('This online order is not paid yet, so no rider can be sent.');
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
            $order = $this->stateMachine->transition($order, 'rider_assigned', OrderStateMachine::ACTOR_ADMIN);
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

        $cancelled = $this->cancellation->cancel($order, $reasonCode, $note, AppOrderCancellation::ADMIN_CANCELLABLE, OrderStateMachine::ACTOR_ADMIN);
        if ($cancelled === null) {
            throw new DomainException('This order can no longer be cancelled: it has left the store. Refund items after delivery instead.');
        }

        return $cancelled;
    }
}

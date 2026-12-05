<?php

namespace App\Orders\Services;

use App\Delivery\DeliveryDispatcher;
use App\Delivery\Services\RiderEligibility;
use App\Models\CustomerOrder;
use App\Models\Rider;
use App\Orders\Events\OrderStatusChanged;
use App\Orders\Exceptions\OrderTransitionException;
use App\Stores\Enums\DeliveryMode;
use Illuminate\Support\Facades\DB;

class OrderStateMachine
{
    public const ACTOR_CUSTOMER = 'customer';

    public const ACTOR_SELLER = 'seller';

    public const ACTOR_RIDER = 'rider';

    public const ACTOR_ADMIN = 'admin';

    public const ACTOR_SYSTEM = 'system';

    /** @var list<string> */
    public const FLOW = [
        'placed',
        'accepted',
        'picking',
        'packed',
        'rider_assigned',
        'picked_up',
        'arriving',
        'delivered',
    ];

    /** @var array<string, string> */
    public const LABELS = [
        'placed' => 'Order placed',
        'accepted' => 'Accepted by store',
        'picking' => 'Packing your order',
        'packed' => 'Packed & ready',
        'rider_assigned' => 'Rider assigned',
        'picked_up' => 'Out for delivery',
        'arriving' => 'Arriving soon',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
        'refunded' => 'Refunded',
    ];

    /** @var array<string, array<string, list<string>>> */
    private const TRANSITIONS = [
        self::ACTOR_SELLER => [
            'placed' => ['accepted'],
            'accepted' => ['picking'],
            'picking' => ['packed'],
        ],
        self::ACTOR_RIDER => [
            'accepted' => ['rider_assigned'],
            'picking' => ['rider_assigned'],
            'packed' => ['rider_assigned'],
            'rider_assigned' => ['picked_up'],
            'picked_up' => ['arriving', 'delivered'],
            'arriving' => ['delivered'],
        ],
        self::ACTOR_ADMIN => [
            'placed' => ['accepted', 'rider_assigned'],
            'accepted' => ['picking', 'rider_assigned'],
            'picking' => ['packed', 'rider_assigned'],
            'packed' => ['rider_assigned'],
            'rider_assigned' => ['picked_up'],
            'picked_up' => ['arriving'],
            'arriving' => ['delivered'],
        ],
        self::ACTOR_SYSTEM => [
            'placed' => ['accepted'],
        ],
        self::ACTOR_CUSTOMER => [],
    ];

    public function __construct(
        private readonly AppOrderDelivered $delivered,
        private readonly AppOrderCharges $charges,
        private readonly DeliveryDispatcher $dispatcher,
        private readonly RiderEligibility $eligibility,
    ) {}

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? ucfirst($status);
    }

    public static function nextForActor(string $current, string $actor): ?string
    {
        $allowed = self::TRANSITIONS[$actor][$current] ?? [];

        return $allowed[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $context
     *
     * @throws OrderTransitionException
     */
    public function transition(CustomerOrder $order, string $to, string $actor, array $context = []): CustomerOrder
    {
        if (! array_key_exists($actor, self::TRANSITIONS)) {
            throw new OrderTransitionException("Unknown order actor [{$actor}].", 'invalid_actor', 400);
        }

        if (in_array($to, ['cancelled', 'refunded'], true)) {
            throw new OrderTransitionException('Cancellations and refunds must go through their dedicated services.', 'invalid_state', 409);
        }

        /** @var array{order: CustomerOrder, from: string} $result */
        $result = DB::transaction(function () use ($order, $to, $actor, $context): array {
            /** @var CustomerOrder $locked */
            $locked = CustomerOrder::query()
                ->whereKey($order->id)
                ->with(['items', 'delivery'])
                ->lockForUpdate()
                ->firstOrFail();

            if (isset($context['expected_status']) && $locked->status !== $context['expected_status']) {
                throw new OrderTransitionException('The order has changed since you opened it. Check it and try again.');
            }

            $from = (string) $locked->status;
            $allowed = self::TRANSITIONS[$actor][$from] ?? [];
            if (! in_array($to, $allowed, true)) {
                throw new OrderTransitionException($this->forbiddenMessage($actor, $from, $to), 'invalid_state', 409);
            }

            $this->guardActorRules($locked, $to, $actor, $context);
            $this->applyDeliverySideEffects($locked, $to, $actor, $context);

            $timeline = (array) $locked->timeline;
            $timeline[] = [
                'status' => $to,
                'label' => self::label($to),
                'at' => now()->toIso8601String(),
            ];
            $locked->status = $to;
            $locked->timeline = $timeline;

            if ($to === 'delivered') {
                $locked->delivered_at = now();
                if ($locked->payment_method === 'cod' && $locked->payment_status === 'pending') {
                    $locked->payment_status = 'paid';
                }
            }

            $locked->save();

            return ['order' => $locked, 'from' => $from];
        });

        $updated = $result['order']->fresh(['items', 'delivery']) ?? $result['order'];
        $from = $result['from'];

        DB::afterCommit(function () use ($updated, $from, $to, $actor): void {
            OrderStatusChanged::dispatch($updated, $from, $to, $actor);

            if ($to === 'delivered') {
                $this->delivered->handle($updated);
            }
        });

        return $updated;
    }

    /** @param array<string, mixed> $context */
    private function guardActorRules(CustomerOrder $order, string $to, string $actor, array $context): void
    {
        // An online order still "placed" is unpaid: it moves on only when the payment is confirmed (system)
        if (in_array($actor, [self::ACTOR_SELLER, self::ACTOR_ADMIN], true) && $order->status === 'placed' && $order->payment_method !== 'cod') {
            throw new OrderTransitionException('This online order is not paid yet. It is accepted automatically once the payment is confirmed.', 'invalid_state', 409);
        }

        if ($actor !== self::ACTOR_RIDER) {
            return;
        }

        $rider = $context['rider'] ?? null;
        if (! $rider instanceof Rider) {
            throw new OrderTransitionException('Active rider is required.', 'forbidden', 403);
        }

        if ($to === 'rider_assigned') {
            // Checked again here, under the order lock, so a rider can't claim a job outside their queue
            if (! $this->eligibility->allows($rider, $order)) {
                throw new OrderTransitionException('This order is not in your delivery queue.', 'forbidden', 403);
            }
            if ($order->delivery && ($order->delivery->rider_id !== null || $order->delivery->provider !== 'own_rider')) {
                throw new OrderTransitionException('Order already taken by another rider.', 'already_assigned', 409);
            }

            return;
        }

        if (! $order->delivery || $order->delivery->rider_id !== $rider->id) {
            throw new OrderTransitionException('This order is not assigned to you.', 'forbidden', 403);
        }

        if ($to === 'delivered') {
            $otp = trim((string) ($context['delivery_otp'] ?? ''));
            if ($otp === '' || $otp !== (string) $order->delivery_otp) {
                throw new OrderTransitionException('Wrong delivery OTP. Ask the customer for the 4-digit code.', 'invalid_otp', 422);
            }
        }
    }

    /** @param array<string, mixed> $context */
    private function applyDeliverySideEffects(CustomerOrder $order, string $to, string $actor, array $context): void
    {
        if ($actor === self::ACTOR_RIDER && $to === 'rider_assigned') {
            /** @var Rider $rider */
            $rider = $context['rider'];
            $delivery = $this->dispatcher->dispatch($order, 'own_rider', $rider);
            $order->setRelation('delivery', $delivery);

            return;
        }

        // A Shadowfax store's packed order goes to Shadowfax (when it's switched on); it never enters a rider queue
        if ($to === 'packed' && $order->delivery_mode === DeliveryMode::Shadowfax->value && $order->delivery === null
            && $this->dispatcher->shadowfaxAvailable()) {
            $order->setRelation('delivery', $this->dispatcher->dispatch($order, 'shadowfax'));

            return;
        }

        $delivery = $order->delivery;
        if ($delivery === null || ! in_array($to, ['picked_up', 'arriving', 'delivered'], true)) {
            return;
        }

        $updates = ['status' => $to];
        if ($to === 'picked_up') {
            $updates['picked_up_at'] = now();
        }
        if ($to === 'delivered') {
            $updates['delivered_at'] = now();
            $updates['rider_tip_paise'] = $this->charges->riderTip($order);
            if ($order->payment_method === 'cod' && $order->payment_status === 'pending') {
                $updates['cod_collected_paise'] = (int) $order->grand_total;
                if ($delivery->rider_id !== null) {
                    Rider::query()->whereKey($delivery->rider_id)->increment('cod_cash_in_hand_paise', (int) $order->grand_total);
                }
            }
        }

        $delivery->forceFill($updates)->save();
    }

    private function forbiddenMessage(string $actor, string $from, string $to): string
    {
        if ($actor === self::ACTOR_SELLER) {
            return "Sellers cannot move an order from {$from} to {$to}.";
        }

        if ($actor === self::ACTOR_RIDER) {
            return "Riders cannot move an order from {$from} to {$to}.";
        }

        return 'This order cannot move any further.';
    }
}

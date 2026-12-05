<?php

namespace App\Orders\Services;

use App\Coupons\Contracts\CouponRedemptionInterface;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Listing;
use App\Orders\Events\OrderStatusChanged;
use App\Payments\Services\AppOrderPaymentService;
use App\Payments\Services\PaymentSettingsService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling an app order (customer_orders), by the customer or because an online payment was never made: the stock
 * goes back, the coupon can be used again, and a paid order is refunded through the gateway.
 */
class AppOrderCancellation
{
    /** Statuses a customer may still cancel from (before the rider has it). */
    public const CANCELLABLE = ['placed', 'accepted', 'picking'];

    public const REASON_UNPAID = 'payment_not_completed';

    public function __construct(
        private readonly CouponRedemptionInterface $coupons,
        private readonly AppOrderPaymentService $payments,
        private readonly PaymentSettingsService $settings,
    ) {}

    /** Admin can also cancel once packed or a rider is on the way to the store, but not after pickup */
    public const ADMIN_CANCELLABLE = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned'];

    /**
     * Returns the cancelled order, or null when it can no longer be cancelled.
     *
     * @param  list<string>  $allowedStatuses  the customer's by default; admin passes ADMIN_CANCELLABLE
     */
    public function cancel(
        CustomerOrder $order,
        string $reasonCode,
        ?string $note = null,
        array $allowedStatuses = self::CANCELLABLE,
        string $actor = OrderStateMachine::ACTOR_CUSTOMER,
    ): ?CustomerOrder {
        /** @var array{order: CustomerOrder, from: string}|null $cancelled */
        $cancelled = DB::transaction(function () use ($order, $reasonCode, $note, $allowedStatuses): ?array {
            /** @var CustomerOrder $locked */
            $locked = CustomerOrder::query()->whereKey($order->id)->with('items')->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $allowedStatuses, true)) {
                return null;
            }

            $from = (string) $locked->status;

            // A rider already assigned no longer has the order to collect
            CustomerOrderDelivery::query()->where('customer_order_id', $locked->id)
                ->whereIn('status', ['pending', 'assigned'])->update(['status' => 'cancelled']);

            foreach ($locked->items as $item) {
                Listing::withTrashed()->where('store_id', $locked->store_id)->whereKey($item->listing_id)->increment('stock', $item->qty);
            }

            $locked->status = 'cancelled';
            $locked->cancelled_at = now();
            $locked->cancel_reason_code = $reasonCode;
            $locked->cancel_note = $note;
            $timeline = (array) $locked->timeline;
            $timeline[] = ['status' => 'cancelled', 'label' => OrderStateMachine::label('cancelled'), 'at' => now()->toIso8601String()];
            $locked->timeline = $timeline;
            $locked->save();

            return ['order' => $locked, 'from' => $from];
        });

        if ($cancelled === null) {
            return null;
        }

        $cancelledOrder = $cancelled['order'];
        OrderStatusChanged::dispatch($cancelledOrder, $cancelled['from'], 'cancelled', $actor);

        // A coupon used on the order can be used again
        $this->coupons->release(self::couponReference((string) $cancelledOrder->id));

        // Paid online: the money goes back through the gateway. If the gateway is down, the order stays cancelled and
        // the charge stays captured, so the team can see the refund is still owed
        try {
            $this->payments->refund($cancelledOrder, $reasonCode);
        } catch (DomainException $e) {
            report($e);
        }

        return $cancelledOrder->fresh(['items']) ?? $cancelledOrder;
    }

    /**
     * Online orders still unpaid after the time set in Admin → Payment Settings. Returns how many were cancelled.
     */
    public function expireUnpaid(): int
    {
        $minutes = max(5, $this->settings->get()->pendingExpiryMinutes);
        $count = 0;

        CustomerOrder::query()
            ->where('status', 'placed')
            ->where('payment_method', '!=', 'cod')
            ->where('payment_status', 'pending')
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->orderBy('created_at')
            ->limit(200)
            ->get()
            ->each(function (CustomerOrder $order) use (&$count) {
                if ($this->cancel($order, self::REASON_UNPAID, 'Payment was not completed in time.') !== null) {
                    $count++;
                }
            });

        return $count;
    }

    /** How the Coupons module knows an app order (its redemptions are keyed by order reference). */
    public static function couponReference(string $orderId): string
    {
        return 'app:'.$orderId;
    }
}

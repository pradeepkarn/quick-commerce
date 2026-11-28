<?php

namespace App\Alerts\Listeners;

use App\Alerts\OrderAlerts;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Events\CustomerRefundChanged;
use App\Orders\Events\OrderPlaced;
use App\Orders\Events\SellerOrderCancelled;
use App\Orders\Events\SellerOrderReturnedToOrigin;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\Returns\Events\ReturnRequested;
use App\Returns\Models\ReturnRequest;
use App\Shipping\Events\ShipmentDeliveryFailed;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns order events into the owner's alerts (docs/prompts/order-alerts.md, R3). An alert that cannot be built is
 * logged and skipped: it never stops the order, refund or return that triggered it.
 */
class OrderAlertSubscriber
{
    public function __construct(private readonly OrderAlerts $alerts) {}

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            OrderPlaced::class => 'orderPlaced',
            SellerOrderCancelled::class => 'packageCancelled',
            CustomerRefundChanged::class => 'refundChanged',
            ReturnRequested::class => 'returnRequested',
            ShipmentDeliveryFailed::class => 'deliveryFailed',
            SellerOrderReturnedToOrigin::class => 'returnedToOrigin',
        ];
    }

    public function orderPlaced(OrderPlaced $event): void
    {
        $this->safely(function () use ($event) {
            $order = Order::with('sellerOrders')->find($event->orderId);
            if (! $order) {
                return;
            }
            $online = $order->payment_method === PaymentMethod::Online;

            $this->alerts->send('new_order', $order, $online ? 'New order, paid online' : 'New order, cash on delivery', [
                'Sellers' => $order->sellerOrders->pluck('seller_store_name')->unique()->implode(', '),
                'Items' => (string) $order->sellerOrders->sum(fn (SellerOrder $p) => $p->items()->sum('qty')),
            ]);
        });
    }

    public function packageCancelled(SellerOrderCancelled $event): void
    {
        $this->safely(function () use ($event) {
            $package = SellerOrder::with('order')->find($event->sellerOrderId);
            $order = $package?->order;
            // An online order that was never paid (left at the payment page) is not news
            if (! $order || ($order->payment_method === PaymentMethod::Online && $order->payment_status !== PaymentStatus::Completed)) {
                return;
            }

            $by = match ($event->actorType) {
                'customer' => 'the customer',
                'seller' => 'the seller',
                'system' => 'the system',
                default => 'admin',
            };

            $this->alerts->send('cancelled', $order, "Package cancelled by {$by}", [
                'Seller' => $package->seller_store_name,
                'Package total' => '₹'.number_format($package->customerTotalPaise() / 100, 2),
                'Reason' => (string) ($event->reason ?: '—'),
            ], $order->payment_method === PaymentMethod::Online ? 'Paid online: a refund has been started for this package (see Admin → Refunds).' : null);
        });
    }

    public function refundChanged(CustomerRefundChanged $event): void
    {
        $this->safely(function () use ($event) {
            $refund = CustomerRefund::with('order')->find($event->refundId);
            $order = $refund?->order;
            if (! $order) {
                return;
            }

            [$headline, $note] = match ($event->change) {
                CustomerRefundChanged::NEEDS_ACTION => ['Refund needs your action', 'Razorpay could not refund this payment by itself (for example, not enough balance in the Razorpay account). Refund it in the Razorpay dashboard and record its refund ID in Admin → Refunds, or pay the customer by UPI or bank there. Never both.'],
                CustomerRefundChanged::STARTED => ['Refund to pay', 'Cash on delivery order: pay the customer by UPI or bank, then mark it paid in Admin → Refunds.'],
                CustomerRefundChanged::PAID => ['Refund paid', null],
                CustomerRefundChanged::FAILED => ['Refund failed', 'The customer has been asked to check their UPI or bank details.'],
                CustomerRefundChanged::DETAILS_ADDED, CustomerRefundChanged::DETAILS_CHANGED => [
                    $event->change === CustomerRefundChanged::DETAILS_ADDED ? 'Customer added refund details' : 'Customer changed refund details',
                    $order->payment_method === PaymentMethod::Online
                        ? 'Pay it to these details in Admin → Refunds (Mark paid with the UTR), unless you already refunded it in the Razorpay dashboard: then record that refund ID there instead. Never both.'
                        : 'Pay it to these details in Admin → Refunds, then Mark paid with the UTR.',
                ],
                default => [null, null],
            };
            if ($headline === null) {
                return;
            }

            $rows = [
                'Refund' => '₹'.number_format($refund->amount_paise / 100, 2),
                'Paid to' => $refund->payoutDestination(),
            ];
            if (filled($refund->gateway_refund_id) || filled($refund->utr)) {
                $rows['Reference'] = (string) ($refund->gateway_refund_id ?: $refund->utr);
            }
            if (filled($refund->failure_reason)) {
                $rows['Reason'] = (string) $refund->failure_reason;
            }

            $this->alerts->send('refund', $order, $headline, $rows, $note);
        });
    }

    public function returnRequested(ReturnRequested $event): void
    {
        $this->safely(function () use ($event) {
            $return = ReturnRequest::with('items')->find($event->returnRequestId);
            $order = $return ? Order::find($return->order_id) : null;
            if (! $return || ! $order) {
                return;
            }
            $package = SellerOrder::find($return->seller_order_id);

            $this->alerts->send('return', $order, 'Return requested', [
                'Seller' => (string) ($package->seller_store_name ?? '—'),
                'Reason' => $return->reason->label(),
                'Customer wants' => $return->preference === ReturnRequest::PREFERENCE_REPLACEMENT ? 'A replacement' : 'A refund',
                'Units' => (string) $return->items->sum('units'),
            ]);
        });
    }

    public function deliveryFailed(ShipmentDeliveryFailed $event): void
    {
        $this->safely(function () use ($event) {
            $package = SellerOrder::with('order')->find($event->sellerOrderId);
            if (! $package?->order) {
                return;
            }

            $this->alerts->send('delivery', $package->order, "Delivery failed (attempt {$event->attemptCount})", [
                'Seller' => $package->seller_store_name,
                'Courier said' => (string) ($event->reason ?: '—'),
            ]);
        });
    }

    public function returnedToOrigin(SellerOrderReturnedToOrigin $event): void
    {
        $this->safely(function () use ($event) {
            $package = SellerOrder::with('order')->find($event->sellerOrderId);
            if (! $package?->order) {
                return;
            }

            $this->alerts->send('delivery', $package->order, 'Package returned to the seller (RTO)', [
                'Seller' => $package->seller_store_name,
                'Reason' => (string) ($event->reason ?: '—'),
            ]);
        });
    }

    private function safely(callable $build): void
    {
        try {
            $build();
        } catch (Throwable $e) {
            Log::warning('Order alert skipped: '.$e->getMessage());
        }
    }
}

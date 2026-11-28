<?php

namespace App\Payments\Services;

use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\SellerOrder;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hold, then capture (docs/prompts/hold-capture.md): when a held payment is captured. As soon as a package of the order
 * is packed (or shipped, delivered), and by `capture_by` at the latest; an order whose every package was cancelled is
 * never captured (its hold is released).
 */
class HeldPaymentCapture
{
    /** A package in one of these has been packed: the money is captured */
    public const PACKED_OR_LATER = [
        SellerOrderStatus::Packed, SellerOrderStatus::Shipped, SellerOrderStatus::Delivered,
        SellerOrderStatus::PartiallyDelivered, SellerOrderStatus::ReturnedToOrigin, SellerOrderStatus::LostInTransit,
        SellerOrderStatus::PartiallyRefunded, SellerOrderStatus::Refunded,
    ];

    public function __construct(private readonly OnlinePaymentService $payments) {}

    /** After a package changed status: captures the order's held payment when a package is packed or later. Never throws. */
    public function forOrder(string $orderId): void
    {
        try {
            $payment = $this->heldPayment($orderId);
            if ($payment !== null && $this->anyPacked($orderId)) {
                $this->payments->captureHeld($payment);
            }
        } catch (Throwable $e) {
            Log::warning("Capturing the held payment of order {$orderId} failed: {$e->getMessage()}");
        }
    }

    /**
     * The hourly job: captures held payments whose order has a package packed or that reached capture_by, releases those
     * whose every package was cancelled.
     *
     * @return array{captured: int, released: int, failed: int}
     */
    public function run(): array
    {
        $counts = ['captured' => 0, 'released' => 0, 'failed' => 0];
        $held = Payment::where('capture_mode', Payment::CAPTURE_MANUAL)
            ->where('status', PaymentAttemptStatus::Authorized->value)
            ->whereNotNull('held_at')
            ->whereNull('hold_released_at')
            ->get();

        foreach ($held as $payment) {
            $open = SellerOrder::where('order_id', $payment->order_id)->where('status', '!=', SellerOrderStatus::Cancelled->value)->exists();
            if (! $open) {
                $this->payments->releaseHold($payment->order_id);
                $counts['released']++;

                continue;
            }
            if (! $this->anyPacked($payment->order_id) && ($payment->capture_by === null || $payment->capture_by->isFuture())) {
                continue;
            }
            $this->payments->captureHeld($payment) ? $counts['captured']++ : $counts['failed']++;
        }

        return $counts;
    }

    private function heldPayment(string $orderId): ?Payment
    {
        return Payment::where('order_id', $orderId)->get()->first(fn (Payment $payment) => $payment->isHeld());
    }

    private function anyPacked(string $orderId): bool
    {
        return SellerOrder::where('order_id', $orderId)
            ->whereIn('status', array_map(fn (SellerOrderStatus $s) => $s->value, self::PACKED_OR_LATER))
            ->exists();
    }
}

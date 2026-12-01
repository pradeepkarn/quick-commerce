<?php

namespace App\Orders\Services;

use App\Models\CustomerOrder;

/**
 * Who gets each customer charge on an app order (sprynt-memory.md, "Customer fees"): the delivery, small-cart and
 * handling fees are Sprynt's revenue, and the rider gets the whole tip. Amounts come from the bill saved at checkout.
 */
final class AppOrderCharges
{
    private const PLATFORM_FEES = ['delivery_fee', 'small_cart_fee', 'handling_fee'];

    /** @return array<string, int> Charged amounts by fee code, in paise. */
    public function platformFees(CustomerOrder $order): array
    {
        $fees = [];
        foreach ($this->lines($order) as $code => $amount) {
            if (in_array($code, self::PLATFORM_FEES, true)) {
                $fees[$code] = $amount;
            }
        }

        return $fees;
    }

    /** The tip the customer added, in paise; all of it goes to the rider. */
    public function riderTip(CustomerOrder $order): int
    {
        return $this->lines($order)['tip'] ?? 0;
    }

    /**
     * The saved bill's lines as code => amount in paise.
     *
     * @return array<string, int>
     */
    private function lines(CustomerOrder $order): array
    {
        $bill = $order->getAttribute('bill_snapshot');
        $lines = is_array($bill) && is_array($bill['lines'] ?? null) ? $bill['lines'] : [];

        $amounts = [];
        foreach ($lines as $line) {
            if (is_array($line) && is_string($line['code'] ?? null) && is_numeric($line['amount'] ?? null)) {
                $amounts[$line['code']] = (int) $line['amount'];
            }
        }

        return $amounts;
    }
}

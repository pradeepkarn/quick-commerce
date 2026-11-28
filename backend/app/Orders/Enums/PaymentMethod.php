<?php

namespace App\Orders\Enums;

enum PaymentMethod: string
{
    case CashOnDelivery = 'cash_on_delivery';
    case Online = 'online';

    /**
     * What the seller and courier need to know about this package's payment.
     */
    public function collectionNote(int $packageTotalPaise): string
    {
        return match ($this) {
            self::CashOnDelivery => $packageTotalPaise > 0
                ? 'Cash on Delivery: the courier collects ₹'.number_format($packageTotalPaise / 100).' from the customer'
                : 'Nothing to collect',
            self::Online => 'Paid online: prepaid, nothing to collect',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::CashOnDelivery => 'Cash on Delivery',
            self::Online => 'Online payment',
        };
    }
}

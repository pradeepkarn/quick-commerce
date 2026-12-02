<?php

namespace App\Payments\Enums;

/**
 * How the customer pays, as payment settings and fee rules see it. App orders store their method more finely
 * ("cod", "upi", "card"…); every non-COD method is Online here.
 */
enum PaymentMethod: string
{
    case CashOnDelivery = 'cash_on_delivery';
    case Online = 'online';

    public static function forAppMethod(string $appMethod): self
    {
        return $appMethod === 'cod' ? self::CashOnDelivery : self::Online;
    }

    public function label(): string
    {
        return match ($this) {
            self::CashOnDelivery => 'Cash on Delivery',
            self::Online => 'Online payment',
        };
    }
}

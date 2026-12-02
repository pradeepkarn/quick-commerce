<?php

namespace App\Payments\Gateways;

use App\Payments\Contracts\PaymentGatewayInterface;
use App\Payments\Enums\PaymentMethod;
use App\Payments\Enums\PaymentMode;

class CashOnDeliveryGateway implements PaymentGatewayInterface
{
    public function code(): string
    {
        return 'cod';
    }

    public function label(): string
    {
        return 'Cash on Delivery';
    }

    public function method(): PaymentMethod
    {
        return PaymentMethod::CashOnDelivery;
    }

    public function isOnline(): bool
    {
        return false;
    }

    public function isConfigured(PaymentMode $mode): bool
    {
        return true;
    }
}

<?php

namespace App\Payments\Contracts;

use App\Payments\Enums\PaymentMethod;
use App\Payments\Enums\PaymentMode;

/**
 * One payment gateway (cash on delivery, Razorpay, ...). Online gateways add starting, verifying, webhooks and refunds
 * on top of this.
 */
interface PaymentGatewayInterface
{
    /**
     * Stable code used in config and on `payments.gateway`, e.g. "cod", "razorpay".
     */
    public function code(): string;

    /**
     * Name shown to admins and customers.
     */
    public function label(): string;

    /**
     * The order payment method this gateway takes.
     */
    public function method(): PaymentMethod;

    /**
     * False for cash on delivery: nothing is charged at checkout.
     */
    public function isOnline(): bool;

    /**
     * Are the keys this gateway needs for the mode present in .env?
     */
    public function isConfigured(PaymentMode $mode): bool;
}

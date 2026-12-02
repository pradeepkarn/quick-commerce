<?php

namespace App\Payments\Contracts;

use App\Payments\DTOs\PaymentOptionDto;
use App\Payments\Enums\PaymentMethod;

/**
 * Which payment methods a customer may use for an order, from the admin payment settings.
 */
interface PaymentMethodAvailabilityInterface
{
    /**
     * Methods to show at checkout for this order total, each with whether it can be used and why not.
     * Switched-off methods are left out.
     *
     * @return list<PaymentOptionDto>
     */
    public function options(int $orderTotalPaise): array;

    /**
     * Throws a DomainException with a customer-facing message when the method cannot be used for this total.
     */
    public function assertAllowed(PaymentMethod $method, int $orderTotalPaise): void;
}

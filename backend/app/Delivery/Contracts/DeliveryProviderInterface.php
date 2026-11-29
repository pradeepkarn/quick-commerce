<?php

namespace App\Delivery\Contracts;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;

/**
 * Pluggable delivery partner contract so own riders, Shadowfax Hyperlocal,
 * or any future 3rd-party courier can fulfil quick-commerce orders uniformly.
 */
interface DeliveryProviderInterface
{
    public function code(): string;

    public function dispatch(CustomerOrder $order, ?Rider $rider = null): CustomerOrderDelivery;

    /**
     * @return array{name: string, photo: array<string, mixed>|null, callNumber: string, location: array{lat: float, lng: float}|null, locationAt: string|null}|null
     */
    public function trackingRider(CustomerOrderDelivery $delivery): ?array;
}

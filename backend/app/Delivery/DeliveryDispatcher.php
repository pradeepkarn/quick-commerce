<?php

namespace App\Delivery;

use App\Delivery\Contracts\DeliveryProviderInterface;
use App\Delivery\Providers\OwnRiderProvider;
use App\Delivery\Providers\ShadowfaxProvider;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;
use InvalidArgumentException;

class DeliveryDispatcher
{
    /** @var array<string, DeliveryProviderInterface> */
    private array $providers = [];

    public function __construct(
        OwnRiderProvider $ownRider,
        ShadowfaxProvider $shadowfax,
    ) {
        $this->providers[$ownRider->code()] = $ownRider;
        $this->providers[$shadowfax->code()] = $shadowfax;
    }

    public function provider(string $code): DeliveryProviderInterface
    {
        if (! isset($this->providers[$code])) {
            throw new InvalidArgumentException("Unsupported delivery provider [{$code}].");
        }

        return $this->providers[$code];
    }

    public function dispatch(CustomerOrder $order, string $providerCode = 'own_rider', ?Rider $rider = null): CustomerOrderDelivery
    {
        return $this->provider($providerCode)->dispatch($order, $rider);
    }

    public function trackingRider(CustomerOrderDelivery $delivery): ?array
    {
        $provider = $this->providers[$delivery->provider] ?? null;

        return $provider?->trackingRider($delivery);
    }
}

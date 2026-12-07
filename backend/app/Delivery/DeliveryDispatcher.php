<?php

namespace App\Delivery;

use App\Delivery\Contracts\DeliveryProviderInterface;
use App\Delivery\Providers\OwnRiderProvider;
use App\Delivery\Providers\ShadowfaxProvider;
use App\Delivery\Services\RiderEligibility;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;
use App\Stores\Enums\DeliveryMode;
use DomainException;
use InvalidArgumentException;

class DeliveryDispatcher
{
    /** @var array<string, DeliveryProviderInterface> */
    private array $providers = [];

    public function __construct(
        OwnRiderProvider $ownRider,
        ShadowfaxProvider $shadowfax,
        private readonly RiderEligibility $eligibility,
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

    /**
     * Hand the order to a rider or partner that its delivery mode allows: never a rider outside its queue, and
     * Shadowfax only for a Shadowfax store's order while the provider is switched on.
     *
     * @throws DomainException
     */
    public function dispatch(CustomerOrder $order, string $providerCode = 'own_rider', ?Rider $rider = null): CustomerOrderDelivery
    {
        if ($rider !== null && ! $this->eligibility->allows($rider, $order)) {
            throw new DomainException($order->delivery_mode === DeliveryMode::Shadowfax->value
                ? 'This order goes with Shadowfax, not a rider.'
                : 'That rider does not deliver this store\'s orders.');
        }
        if ($providerCode === 'shadowfax') {
            if ($order->delivery_mode !== DeliveryMode::Shadowfax->value) {
                throw new DomainException('Only a Shadowfax store\'s orders go with Shadowfax.');
            }
            if (! $this->shadowfaxAvailable()) {
                throw new DomainException('Shadowfax is switched off.');
            }
        }

        return $this->provider($providerCode)->dispatch($order, $rider);
    }

    /** Shadowfax works locally as a simulation; live dispatch waits for a real adapter with credentials. */
    public function shadowfaxAvailable(): bool
    {
        return (bool) config('delivery.shadowfax.enabled') && config('delivery.shadowfax.mode') === 'simulate';
    }

    /**
     * @return array{name: string, photo: array<string, mixed>|null, callNumber: string, location: array{lat: float, lng: float}|null, locationAt: string|null}|null
     */
    public function trackingRider(CustomerOrderDelivery $delivery): ?array
    {
        $provider = $this->providers[$delivery->provider] ?? null;

        return $provider?->trackingRider($delivery);
    }
}

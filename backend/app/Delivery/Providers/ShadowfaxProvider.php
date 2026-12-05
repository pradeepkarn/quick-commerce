<?php

namespace App\Delivery\Providers;

use App\Delivery\Contracts\DeliveryProviderInterface;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;
use Illuminate\Support\Str;

/**
 * Shadowfax Hyperlocal, local simulation: a made-up tracking ID and no API call. A live adapter (API keys, webhooks)
 * replaces dispatch() before SHADOWFAX_MODE=live can be used.
 */
class ShadowfaxProvider implements DeliveryProviderInterface
{
    public function code(): string
    {
        return 'shadowfax';
    }

    public function dispatch(CustomerOrder $order, ?Rider $rider = null): CustomerOrderDelivery
    {
        return CustomerOrderDelivery::query()->updateOrCreate(
            ['customer_order_id' => $order->id],
            [
                'provider' => $this->code(),
                'rider_id' => null,
                'external_tracking_id' => 'SFX-'.strtoupper(Str::random(10)),
                'status' => 'assigned',
                'assigned_at' => now(),
                'meta' => ['partner' => 'Shadowfax Hyperlocal', 'simulated' => true],
            ]
        );
    }

    public function trackingRider(CustomerOrderDelivery $delivery): ?array
    {
        $meta = $delivery->meta ?? [];

        return [
            'name' => (string) ($meta['rider_name'] ?? 'Shadowfax Partner'),
            'photo' => null,
            'callNumber' => (string) ($meta['rider_phone'] ?? '0000000000'),
            'location' => isset($meta['lat'], $meta['lng'])
                ? ['lat' => (float) $meta['lat'], 'lng' => (float) $meta['lng']]
                : null,
            'locationAt' => $meta['location_at'] ?? null,
        ];
    }
}

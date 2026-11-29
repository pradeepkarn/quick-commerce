<?php

namespace App\Delivery\Providers;

use App\Delivery\Contracts\DeliveryProviderInterface;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;

class OwnRiderProvider implements DeliveryProviderInterface
{
    public function code(): string
    {
        return 'own_rider';
    }

    public function dispatch(CustomerOrder $order, ?Rider $rider = null): CustomerOrderDelivery
    {
        return CustomerOrderDelivery::query()->updateOrCreate(
            ['customer_order_id' => $order->id],
            [
                'provider' => $this->code(),
                'rider_id' => $rider?->id,
                'status' => $rider ? 'assigned' : 'pending',
                'assigned_at' => $rider ? now() : null,
            ]
        );
    }

    public function trackingRider(CustomerOrderDelivery $delivery): ?array
    {
        $rider = $delivery->rider;
        if (! $rider) {
            return null;
        }

        return [
            'name' => $rider->name,
            'photo' => null,
            'callNumber' => $rider->phone,
            'location' => ($rider->current_lat !== null && $rider->current_lng !== null)
                ? ['lat' => (float) $rider->current_lat, 'lng' => (float) $rider->current_lng]
                : null,
            'locationAt' => $rider->location_updated_at?->toIso8601String(),
        ];
    }
}

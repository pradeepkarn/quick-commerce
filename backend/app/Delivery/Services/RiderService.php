<?php

namespace App\Delivery\Services;

use App\Http\Resources\Api\V1\RiderProfileResource;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;
use App\Orders\Services\OrderStateMachine;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class RiderService
{
    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly RiderEligibility $eligibility,
    ) {}

    public function profileResource(Rider $rider): RiderProfileResource
    {
        $deliveredCount = CustomerOrderDelivery::query()
            ->where('rider_id', $rider->id)
            ->where('status', 'delivered')
            ->count();

        $earningsPaise = (int) CustomerOrderDelivery::query()
            ->where('rider_id', $rider->id)
            ->where('status', 'delivered')
            ->sum(DB::raw('rider_fee_paise + rider_tip_paise'));

        return new RiderProfileResource($rider, $deliveredCount, $earningsPaise);
    }

    public function setOnline(Rider $rider, bool $isOnline): RiderProfileResource
    {
        $rider->update(['is_online' => $isOnline]);

        return $this->profileResource($rider);
    }

    public function updateLocation(Rider $rider, float $lat, float $lng): void
    {
        $rider->update([
            'current_lat' => $lat,
            'current_lng' => $lng,
            'location_updated_at' => now(),
        ]);
    }

    /**
     * Unassigned orders this rider may claim: own-rider orders of their merchant, or platform-pool orders.
     * Pickup and a short job summary only; customer details come with the assignment.
     *
     * @return Collection<int, CustomerOrder>
     */
    public function availableOrders(Rider $rider): Collection
    {
        if (! $rider->is_active) {
            return new Collection;
        }

        return $this->eligibility->scope(CustomerOrder::query(), $rider)
            ->whereIn('status', ['accepted', 'picking', 'packed'])
            ->whereDoesntHave('delivery', fn ($q) => $q->whereNotNull('rider_id')->orWhere('provider', '!=', 'own_rider'))
            ->with('items')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();
    }

    /** @return Collection<int, CustomerOrder> */
    public function activeOrders(Rider $rider): Collection
    {
        return CustomerOrder::query()
            ->whereHas('delivery', fn ($q) => $q->where('rider_id', $rider->id)->whereIn('status', ['assigned', 'picked_up', 'arriving']))
            ->with(['items', 'delivery'])
            ->orderByDesc('created_at')
            ->get();
    }

    public function acceptOrder(Rider $rider, string $orderId): ?CustomerOrder
    {
        $order = CustomerOrder::query()->find($orderId);
        if (! $order) {
            return null;
        }

        return $this->stateMachine->transition($order, 'rider_assigned', OrderStateMachine::ACTOR_RIDER, [
            'rider' => $rider,
        ]);
    }

    public function updateStatus(Rider $rider, string $orderId, string $status, ?string $deliveryOtp): ?CustomerOrder
    {
        $order = CustomerOrder::query()->find($orderId);
        if (! $order) {
            return null;
        }

        return $this->stateMachine->transition($order, $status, OrderStateMachine::ACTOR_RIDER, [
            'rider' => $rider,
            'delivery_otp' => $deliveryOtp,
        ]);
    }
}

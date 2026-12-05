<?php

namespace App\Orders\Services;

use App\Models\CustomerOrder;
use App\Orders\Exceptions\OrderTransitionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class SellerOrderService
{
    public function __construct(
        private readonly OrderStateMachine $stateMachine,
    ) {}

    /** @return Collection<int, CustomerOrder> */
    public function orders(int $merchantId, string $storeId, string $status): Collection
    {
        return $this->ownedOrders($merchantId, $storeId)
            ->with(['user', 'items'])
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();
    }

    /**
     * @param  bool  $mayAccept  Accepting a new order is for owners and managers; pickers only pick and pack.
     *
     * @throws OrderTransitionException
     */
    public function advanceOrder(int $merchantId, string $storeId, string $id, bool $mayAccept = true): ?CustomerOrder
    {
        $order = $this->ownedOrders($merchantId, $storeId)->find($id);
        if (! $order) {
            return null;
        }

        if (! $mayAccept && $order->status === 'placed') {
            throw new OrderTransitionException('Only the owner or a manager can accept new orders.', 'forbidden', 403);
        }

        $next = OrderStateMachine::nextForActor((string) $order->status, OrderStateMachine::ACTOR_SELLER);
        if ($next === null) {
            throw new OrderTransitionException('Order cannot be advanced further by seller.', 'invalid_state', 409);
        }

        $updated = $this->stateMachine->transition($order, $next, OrderStateMachine::ACTOR_SELLER);

        return $updated->load(['user', 'items']);
    }

    /** @return Builder<CustomerOrder> */
    private function ownedOrders(int $merchantId, string $storeId): Builder
    {
        return CustomerOrder::query()->where('merchant_id', $merchantId)->where('store_id', $storeId);
    }
}

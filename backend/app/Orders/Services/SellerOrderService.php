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
    public function orders(string $status): Collection
    {
        return CustomerOrder::query()
            ->with(['user', 'items'])
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();
    }

    /** @throws OrderTransitionException */
    public function advanceOrder(string $id): ?CustomerOrder
    {
        $order = CustomerOrder::query()->with(['user', 'items'])->find($id);
        if (! $order) {
            return null;
        }

        $next = OrderStateMachine::nextForActor((string) $order->status, OrderStateMachine::ACTOR_SELLER);
        if ($next === null) {
            throw new OrderTransitionException('Order cannot be advanced further by seller.', 'invalid_state', 409);
        }

        $updated = $this->stateMachine->transition($order, $next, OrderStateMachine::ACTOR_SELLER);

        return $updated->load(['user', 'items']);
    }
}

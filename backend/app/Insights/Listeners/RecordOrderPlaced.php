<?php

namespace App\Insights\Listeners;

use App\Insights\VisitorTracker;
use App\Orders\Events\OrderPlaced;

class RecordOrderPlaced
{
    public function __construct(private readonly VisitorTracker $tracker) {}

    public function handle(OrderPlaced $event): void
    {
        $this->tracker->recordForUser($event->userId, 'order_placed', meta: [
            'order_id' => $event->orderId,
            'source' => $event->source,
            'listing_ids' => array_values(array_map(fn (array $line) => (int) $line['listing_id'], $event->lines)),
            'items' => array_sum(array_map(fn (array $line) => (int) $line['qty'], $event->lines)),
        ]);
    }
}

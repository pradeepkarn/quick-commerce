<?php

namespace App\Orders\Events;

use App\Models\CustomerOrder;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderStatusChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly CustomerOrder $order,
        public readonly string $from,
        public readonly string $to,
        public readonly string $actor,
    ) {}
}

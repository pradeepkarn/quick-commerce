<?php

namespace App\Returns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer (or admin for them) asked to return items from a package (docs/prompts/order-alerts.md, R3).
 */
class ReturnRequested
{
    use Dispatchable;

    public function __construct(
        public string $returnRequestId,
    ) {}
}

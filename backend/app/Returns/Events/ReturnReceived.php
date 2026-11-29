<?php

namespace App\Returns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer's return pickup reached us.
 */
class ReturnReceived
{
    use Dispatchable;

    public function __construct(
        public string $returnRequestId,
    ) {}
}

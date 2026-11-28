<?php

namespace App\Returns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer's return pickup reached us (docs/prompts/artisan-makers.md, A3).
 */
class ReturnReceived
{
    use Dispatchable;

    public function __construct(
        public string $returnRequestId,
    ) {}
}

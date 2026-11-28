<?php

namespace App\Orders\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something about a customer refund that the owner may need to know (docs/prompts/order-alerts.md, R3).
 */
class CustomerRefundChanged
{
    use Dispatchable;

    /** A refund to pay by hand (cash on delivery orders) */
    public const STARTED = 'started';

    /** The gateway would not refund an online payment by itself */
    public const NEEDS_ACTION = 'needs_action';

    public const PAID = 'paid';

    public const FAILED = 'failed';

    /** The customer gave UPI or bank details for a refund to pay by hand, or changed them */
    public const DETAILS_ADDED = 'details_added';

    public const DETAILS_CHANGED = 'details_changed';

    public function __construct(
        public string $refundId,
        public string $change,
    ) {}
}

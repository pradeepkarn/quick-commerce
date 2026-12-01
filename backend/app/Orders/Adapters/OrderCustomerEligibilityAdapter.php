<?php

namespace App\Orders\Adapters;

use App\Coupons\Contracts\CustomerEligibilityInterface;
use App\Models\CustomerOrder;

/**
 * "First order only" coupons: a customer (by user id) with no app order that wasn't cancelled.
 */
class OrderCustomerEligibilityAdapter implements CustomerEligibilityInterface
{
    public function isFirstOrder(string $customerReference): bool
    {
        if ($customerReference === '' || ! ctype_digit($customerReference)) {
            return false;
        }

        return ! CustomerOrder::query()
            ->where('user_id', (int) $customerReference)
            ->where('status', '!=', 'cancelled')
            ->exists();
    }
}

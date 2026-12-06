<?php

namespace App\Fees\Contracts;

use DateTimeInterface;

/**
 * A merchant-specific commission rate (their plan's), replacing the fee schedule's slab rate. Implemented by Billing;
 * only the commission rate changes, the other fees stay from the schedule.
 */
interface CommissionRateOverrideInterface
{
    /** Basis points for the merchant's orders placed at that time, or null to use the schedule. */
    public function commissionBpsFor(int $merchantId, DateTimeInterface $at): ?int;
}

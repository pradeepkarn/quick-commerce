<?php

namespace App\Billing\Enums;

enum BillingMethod: string
{
    /** Charged monthly by Razorpay Subscriptions (Phase 2). */
    case Razorpay = 'razorpay';
    /** Assigned by an admin: complimentary, or paid outside Razorpay. Also used for trials. */
    case Manual = 'manual';
}

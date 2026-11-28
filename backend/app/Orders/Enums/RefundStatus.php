<?php

namespace App\Orders\Enums;

enum RefundStatus: string
{
    /** Nothing to pay back: the customer was never charged for these units (e.g. COD not collected). */
    case NotCollected = 'not_collected';

    /** Customer was charged; awaiting manual payout by admin. */
    case Pending = 'pending';

    /** Sent back to the original payment method through the gateway; waiting for it to complete. */
    case Processing = 'processing';

    /** Paid out by admin; UTR recorded. */
    case Paid = 'paid';

    /** Payout failed (reason recorded); returns to pending when the customer updates payout details. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::NotCollected => 'Not Charged',
            self::Pending => 'Refund Pending',
            self::Processing => 'Refund in Progress',
            self::Paid => 'Refunded',
            self::Failed => 'Refund Failed',
        };
    }

    /**
     * Still owed to the customer (blocks account deletion).
     */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Processing || $this === self::Failed;
    }
}

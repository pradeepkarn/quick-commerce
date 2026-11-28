<?php

namespace App\Orders\Enums;

enum CreditNoteReason: string
{
    case Return = 'return';
    case Undelivered = 'undelivered';
    case Cancelled = 'cancelled';
    case ReturnedToOrigin = 'rto';
    case Lost = 'lost';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Return => 'Sales return',
            self::Undelivered => 'Items not delivered',
            self::Cancelled => 'Order cancelled after invoice',
            self::ReturnedToOrigin => 'Returned to origin (RTO)',
            self::Lost => 'Lost in transit',
            self::Other => 'Post-sale adjustment',
        };
    }

    /**
     * Refund source types are set by other modules (Returns, Orders); unknown ones are still credited.
     */
    public static function forRefundSource(string $sourceType): self
    {
        return match ($sourceType) {
            'return_request' => self::Return,
            'undelivered_item' => self::Undelivered,
            'seller_order_cancellation' => self::Cancelled,
            default => self::Other,
        };
    }
}

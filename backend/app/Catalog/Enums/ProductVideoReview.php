<?php

namespace App\Catalog\Enums;

/**
 * Admin's review of a product video (docs/prompts/product-videos.md, V2). Customers see only approved videos.
 */
enum ProductVideoReview: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}

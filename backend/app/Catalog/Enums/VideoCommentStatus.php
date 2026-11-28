<?php

namespace App\Catalog\Enums;

/**
 * A comment on a reel (docs/prompts/product-videos.md, V3b). Only approved comments are shown to everyone; the writer
 * also sees their own pending and rejected ones.
 */
enum VideoCommentStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Hidden = 'hidden';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Rejected => 'Not approved',
            self::Hidden => 'Hidden',
        };
    }
}

<?php

namespace App\Enquiries\Enums;

enum EnquiryStatus: string
{
    case New = 'new';
    case InDiscussion = 'in_discussion';
    case Done = 'done';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::InDiscussion => 'In discussion',
            self::Done => 'Done (ordered)',
            self::Closed => 'Closed',
        };
    }
}

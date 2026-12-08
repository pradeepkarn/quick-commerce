<?php

namespace App\Enums;

/** What a store says is wrong with a shared catalogue product ("Something wrong?", T5). */
enum CatalogueReportField: string
{
    case Name = 'name';
    case Size = 'size';
    case Photo = 'photo';
    case Barcode = 'barcode';
    case VegMark = 'veg_mark';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Name => 'Name',
            self::Size => 'Size',
            self::Photo => 'Photo',
            self::Barcode => 'Barcode',
            self::VegMark => 'Veg mark',
            self::Other => 'Other',
        };
    }
}

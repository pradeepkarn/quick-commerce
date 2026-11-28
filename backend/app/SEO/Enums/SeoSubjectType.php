<?php

namespace App\SEO\Enums;

/**
 * The kinds of storefront page whose SEO an admin may set. Pages that must never be indexed (cart, checkout,
 * account, filtered listings, …) are deliberately not here.
 */
enum SeoSubjectType: string
{
    case Product = 'product';
    case Category = 'category';
    case Vertical = 'vertical';
    case Seller = 'seller';
    case Route = 'route';

    /**
     * Fixed pages (subject type "route"), keyed by route name.
     */
    public const ROUTES = [
        'products.index' => 'All products',
        'grievance-officer' => 'Grievance officer',
        'sell' => 'Sell on Khilauna',
        'personalised-lamps' => 'Personalised LED lamps (guide)',
        'bulk-orders' => 'Bulk & corporate orders',
    ];

    public function label(): string
    {
        return match ($this) {
            self::Product => 'Product',
            self::Category => 'Category',
            self::Vertical => 'Vertical',
            self::Seller => 'Seller store',
            self::Route => 'Page',
        };
    }
}

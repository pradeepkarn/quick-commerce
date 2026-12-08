<?php

namespace App\Content\Enums;

/** Where a customer app home banner takes the shopper; matches the app's Link types. */
enum AppBannerLinkType: string
{
    case Category = 'category';
    case Product = 'product';
    case Search = 'search';
    case Collection = 'collection';
    case Url = 'url';

    public function label(): string
    {
        return match ($this) {
            self::Category => 'Category',
            self::Product => 'Product',
            self::Search => 'Search words',
            self::Collection => 'Collection',
            self::Url => 'Web link (https)',
        };
    }
}

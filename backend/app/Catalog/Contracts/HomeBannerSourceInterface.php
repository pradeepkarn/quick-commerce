<?php

namespace App\Catalog\Contracts;

/**
 * Where the customer home gets its banners (implemented by App\Content's AppBannerService), so the catalog doesn't
 * depend on the content subsystem. The home builder checks each link against the shopper's store.
 */
interface HomeBannerSourceInterface
{
    /** The most banners the home carousel shows. */
    public const MAX_ON_HOME = 8;

    /**
     * Live banners in carousel order. linkType is category, product, search, collection or url.
     *
     * @return list<array{image: array{url: string, thumbUrl: string, alt: string, width?: int, height?: int}, linkType: string, linkValue: string}>
     */
    public function liveBanners(): array;
}

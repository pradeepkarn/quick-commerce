<?php

namespace App\Catalog\Support;

use Illuminate\Support\Arr;

/**
 * Catalogue addresses used in CMS links and search suggestions ("/products?category=toys", "/{slug}/p/{upid}").
 * The website no longer has these pages (customers shop in the app); the paths stay the same so the app can map them.
 */
final class CatalogPaths
{
    /** @param  array<string, mixed>  $query */
    public static function products(array $query = []): string
    {
        return '/products'.($query === [] ? '' : '?'.Arr::query($query));
    }

    public static function product(string $slug, string $upid): string
    {
        return '/'.rawurlencode($slug).'/p/'.rawurlencode($upid);
    }
}

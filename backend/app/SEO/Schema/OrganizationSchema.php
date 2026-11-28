<?php

namespace App\SEO\Schema;

/**
 * schema.org Organization for the marketplace itself, for the home page. No SearchAction: Google retired the sitelinks search box.
 */
class OrganizationSchema
{
    /**
     * @return array<string, mixed>
     */
    public static function build(): array
    {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => function_exists('brand_name') ? brand_name() : config('app.name'),
            'url' => route('home'),
        ];

        $logo = function_exists('brand_logo_url') ? brand_logo_url('storefront', absolute: true) : null;
        if (filled($logo)) {
            $schema['logo'] = $logo;
        }

        return $schema;
    }
}

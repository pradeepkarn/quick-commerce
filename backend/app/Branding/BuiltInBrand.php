<?php

namespace App\Branding;

/**
 * The Khilauna logo files that ship with the code (public/brand, public/favicon*), made from the
 * branding pack in branding/. They are used in every area (storefront, customer, seller, admin, emails)
 * wherever Admin → Branding has no upload.
 */
final class BuiltInBrand
{
    /** Full logo (wordmark, petals, smile and tagline) for light backgrounds. 600 × 278. */
    public const LOGO = '/brand/khilauna-full.webp';

    /** White full logo for dark backgrounds. */
    public const LOGO_DARK = '/brand/khilauna-full-white.webp';

    /** PNG copy (300 px wide) for emails, which may not show WebP. */
    public const LOGO_EMAIL = '/brand/khilauna-full.png';

    public const LOGO_WIDTH = 600;

    public const LOGO_HEIGHT = 278;

    /** App icon used as a preview of the built-in favicon (the real favicon is /favicon.ico). */
    public const FAVICON_PREVIEW = '/icon-192.png';

    /**
     * The built-in file shown for an upload slot (e.g. "storefront_logo_dark", "favicon").
     */
    public static function forSlot(string $slot): string
    {
        if ($slot === 'favicon') {
            return self::FAVICON_PREVIEW;
        }

        if (str_starts_with($slot, 'email_')) {
            return self::LOGO_EMAIL;
        }

        return str_ends_with($slot, '_dark') ? self::LOGO_DARK : self::LOGO;
    }
}

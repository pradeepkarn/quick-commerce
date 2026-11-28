<?php

namespace App\Makers;

/**
 * The consent a maker gives (docs/prompts/artisan-makers.md, A1). A change of wording is a new VERSION, so each
 * consent record keeps exactly what that person agreed to.
 */
class MakerConsentText
{
    public const VERSION = '2026-11-20';

    public const LANGUAGES = ['en' => 'English', 'hi' => 'हिंदी'];

    public static function text(string $language): string
    {
        return match ($language) {
            'hi' => 'मैं सहमति देता/देती हूँ कि खिलौना (ओरिजिन आइटम्स, फरीदाबाद, हरियाणा) यह जानकारी और फ़ोटो रख सकता है, मेरे हाथ से बने सामान की ख़रीद के बारे में मुझसे फ़ोन, SMS या WhatsApp पर बात कर सकता है, और मेरे लिए सप्लायर खाता बना सकता है। मैं यह सहमति कभी भी वापस ले सकता/सकती हूँ। तब मेरी जानकारी मिटा दी जाएगी, सिवाय उसके जो कानून के अनुसार रखना ज़रूरी है।',
            default => 'I agree that Khilauna (Origin Items, Faridabad, Haryana) may keep these details and photos, contact me by phone, SMS or WhatsApp about buying my handmade products, and create a supplier account for me. I can withdraw this consent at any time. My details will then be deleted, except what the law requires to be kept.',
        };
    }
}

<?php

namespace App\Catalog\Support;

use Illuminate\Support\Facades\Route;

/**
 * Product types (verticals) that have a landing page: a clean address ("/table-lamps") showing the usual
 * filterable product list, with a keyword-led heading, an intro, a buying guide and FAQ around it while no filter
 * is on. Filtered, sorted and later pages stay the plain list, and are not indexed.
 *
 * Wording rule: only what the shop really does. No "best", no delivery promises, no prices typed by hand
 * (the page shows the live starting price).
 */
final class CategoryLandings
{
    /**
     * Keyed by vertical slug.
     *
     * @var array<string, array{
     *   path: string, title: string, description: string, heading: string, intro: string,
     *   guide: list<array{heading: string, text: string}>,
     *   faq: list<array{q: string, a: string}>
     * }>
     */
    public const LANDINGS = [
        'table-lamps' => [
            'path' => 'table-lamps',
            // Primary phrase: acrylic LED table lamp. Supporting: 3D illusion lamp, wooden base, personalised
            // with photo and name, night lamp for kids' room, warm white for bedroom, table lamp for gift.
            'title' => 'Acrylic LED Table Lamps and 3D Illusion Lamps',
            'description' => 'Shop acrylic LED table lamps: 3D illusion lamps, personalised photo and name lamps, and night lamps for kids\' rooms, on wooden bases. Cash on delivery.',
            'heading' => 'Acrylic LED Table Lamps',
            'intro' => 'An acrylic LED table lamp is a clear panel with a design engraved on it, standing in a base that lights it from below. '
                .'Switch it on and the engraved lines glow. Choose from 3D illusion lamps, devotional designs, night lamps for kids\' rooms, '
                .'and personalised table lamps with your own photo and name.',
            'guide' => [
                [
                    'heading' => 'Warm white or colour-changing?',
                    'text' => 'A warm white table lamp gives a soft, calm glow, good for a bedroom, a pooja room or beside a baby\'s cot. '
                        .'Colour-changing lamps move through several colours and are fun in a kids\' room or on a desk.',
                ],
                [
                    'heading' => 'What is a 3D illusion lamp?',
                    'text' => 'A 3D illusion lamp is a flat acrylic sheet. The lines are engraved so that, when the light passes through, '
                        .'the picture looks like it has depth. It takes very little space on a table or shelf.',
                ],
                [
                    'heading' => 'Wooden base, box light or plug-in',
                    'text' => 'A table lamp with a wooden base stands on a side table, shelf or study desk. A wooden box light looks like a small glowing '
                        .'frame and suits a mandir or shelf. A plug-in night lamp goes straight into the wall socket and needs no table at all.',
                ],
                [
                    'heading' => 'A table lamp as a gift',
                    'text' => 'For an anniversary, birthday or housewarming, a personalised table lamp with a photo and name is a gift made for one person only. '
                        .'For family and elders, devotional lamps with Krishna, Ganesha or Durga are a warm choice.',
                ],
            ],
            'faq' => [
                ['q' => 'What is an acrylic LED table lamp?', 'a' => 'It is a clear acrylic panel with a design engraved on it, fitted into a base with LED lights. The light travels up through the panel and makes the engraved lines glow.'],
                ['q' => 'Can I get my own photo or name on a lamp?', 'a' => 'Yes. Personalised table lamps let you send a photo, a name or a date when you order, and the lamp is made with your details.'],
                ['q' => 'Which lamp is good as a night lamp for a kids\' room?', 'a' => 'A warm white lamp gives a gentle light that can stay on at night. Plug-in night lamps are handy when there is no table near the bed.'],
                ['q' => 'How are the lamps powered?', 'a' => 'Most table lamps have an attached power cord. Plug-in night lamps go straight into a wall socket. Each product page says how that lamp is powered.'],
                ['q' => 'Is cash on delivery available?', 'a' => 'Yes. You can pay cash on delivery or pay online at checkout.'],
                ['q' => 'How do I clean an acrylic lamp?', 'a' => 'Switch it off and wipe the panel gently with a soft, dry cloth. Hold the panel by its edges to avoid fingerprints.'],
            ],
        ],
    ];

    /**
     * @return array{path: string, title: string, description: string, heading: string, intro: string, guide: list<array{heading: string, text: string}>, faq: list<array{q: string, a: string}>}|null
     */
    public static function for(string $verticalSlug): ?array
    {
        return self::LANDINGS[$verticalSlug] ?? null;
    }

    public static function routeName(string $verticalSlug): string
    {
        return 'landing.'.$verticalSlug;
    }

    /**
     * The address of a product type's page: its landing page when it has one, otherwise the filtered list.
     */
    public static function verticalUrl(string $verticalSlug): string
    {
        return isset(self::LANDINGS[$verticalSlug]) && Route::has(self::routeName($verticalSlug))
            ? route(self::routeName($verticalSlug))
            : route('products.index', ['vertical' => $verticalSlug]);
    }
}

<?php

/*
|--------------------------------------------------------------------------
| OriginItems catalogue: clean product text, and products held back
|--------------------------------------------------------------------------
|
| Read by the originitems catalog import (config/catalog_import/originitems.php "content"), keyed by the source
| SKU. "products" replaces the source's title, description and highlights; anything not listed keeps the source
| text. "hidden" SKUs are not sold: the import leaves them out, or takes them off sale if an earlier run brought
| them in. Re-run the import after editing this file.
|
| Text states only what the source title or the product photo shows (design, size, light, plug-in or table,
| colour change). Sizes are as the seller lists them.
|
*/

/**
 * A 3D illusion acrylic lamp: the design glows on a clear acrylic panel lit from its base.
 *
 * @param  'table'|'plug'|'box'  $type
 * @param  'warm'|'colour'|'colour7'|'colour16'  $light
 * @param  'devotional'|'anime'|'personalised'|'decor'  $theme
 */
$lamp = function (string $design, string $type, string $light, string $size, string $theme, string $about) {
    $lightName = [
        'warm' => 'Warm White',
        'colour' => 'Colour Changing',
        'colour7' => '7-Colour Changing',
        'colour16' => '16-Colour Changing',
    ][$light];

    $typeName = [
        'table' => '3D Illusion Acrylic Night Lamp',
        'plug' => 'Plug-in 3D Night Lamp',
        'box' => 'Wooden Box Light',
    ][$type];

    $where = [
        'devotional' => 'Made for a pooja room, home temple or bedside, and a thoughtful gift for festivals and housewarmings.',
        'anime' => 'A great pick for any anime fan, and a fun birthday gift.',
        'personalised' => 'A keepsake gift for anniversaries, birthdays and weddings.',
        'decor' => 'Adds a soft glow to a bedroom, desk or living room.',
    ][$theme];

    $build = [
        'table' => 'The design is etched into a clear acrylic panel that lights up from its LED base, so the lines seem to float in the air.',
        'plug' => 'It plugs straight into a wall socket and gives a gentle glow, so it works as a night light in a bedroom, passage or kids\' room.',
        'box' => 'The design glows from inside a wooden box frame, like a lit picture.',
    ][$type];

    $lightLine = [
        'warm' => 'Warm white light, soft enough for night-time.',
        'colour' => 'Changes colour automatically.',
        'colour7' => 'Cycles through 7 colours automatically.',
        'colour16' => 'Lights up in 16 colours.',
    ][$light];

    $highlights = [
        "Design: {$design}",
        $lightLine,
        ['table' => 'Acrylic panel on an LED base', 'plug' => 'Plugs directly into a wall socket', 'box' => 'Wooden box frame with a lit panel'][$type],
        "Size: {$size}",
    ];
    if ($theme === 'personalised') {
        $highlights[] = 'Made to order with the names (and photo or date, where shown) you choose';
    }

    return [
        'title' => "{$design} {$typeName} – {$lightName}, {$size}",
        'description' => "{$about} {$build} {$where}",
        'highlights' => $highlights,
    ];
};

/*
 * Details the customer gives for a made-to-order product (shown above Add to cart, sent to the seller with the order)
 */
$names = ['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40,
    'placeholder' => 'Rahul & Priya', 'help' => 'Exactly as they should appear on it.'];
$date = fn (bool $required) => ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'required' => $required,
    'help' => 'Your wedding, anniversary or another special day.'];
$photo = ['key' => 'photo', 'label' => 'Your photo', 'type' => 'photo', 'required' => true,
    'help' => 'Faces clearly visible. The seller turns it into line art for the lamp.'];
$personalise = fn (array ...$fields) => ['personalisation' => ['fields' => $fields]];

/**
 * A toy, described from its listing and photo.
 *
 * @param  list<string>  $highlights
 */
$toy = fn (string $title, string $description, array $highlights) => [
    'title' => $title,
    'description' => $description,
    'highlights' => $highlights,
];

return [

    'products' => [
        // --- Devotional lamps ---
        'GKD10005' => $lamp('Lord Shiva', 'plug', 'colour7', '11 cm', 'devotional', 'A calm Lord Shiva in meditation.'),
        'GKD10007' => $lamp('Lord Krishna with Flute and Peacock Feather', 'table', 'warm', '13 cm', 'devotional', 'A graceful half-face Lord Krishna with his flute, peacock feather and shankh.'),
        'GKD10060' => $lamp('Durga Mata on Tiger', 'table', 'warm', '15 cm', 'devotional', 'Maa Durga riding her tiger, with her weapons raised.'),
        'GKD10062' => $lamp('Lord Ram', 'plug', 'colour', '6 cm', 'devotional', 'Lord Ram with his bow, against a glowing moon.'),
        'GKD10063' => $lamp('Little Krishna Makhan Chor', 'table', 'warm', '13 cm', 'devotional', 'Little Krishna with his pot of makhan, surrounded by flowers.'),
        'GKD10067' => $lamp('Radha Krishna on Swing', 'table', 'warm', '16 cm', 'devotional', 'Radha and Krishna together on a flower-decked jhula.'),
        'GKD10071' => $lamp('Lord Ram with Bow', 'table', 'warm', '16 cm', 'devotional', 'Lord Ram with his bow, against a rising sun.'),
        'GKD10074' => $lamp('Lord Krishna Playing Flute', 'table', 'warm', '13 cm', 'devotional', 'Lord Krishna playing his flute inside a round lotus frame.'),
        'GKD10075' => $lamp('Lord Ganesha', 'table', 'warm', '13 cm', 'devotional', 'Lord Ganesha within an ornate floral frame.'),
        'GKD10076' => $lamp('Maa Durga', 'table', 'warm', '13 cm', 'devotional', 'Maa Durga with her many arms, for Navratri and every day.'),
        'GKD10077' => $lamp('Maa Yashoda with Bal Krishna', 'table', 'warm', '13 cm', 'devotional', 'Maa Yashoda holding little Krishna close.'),
        'GKD10080' => $lamp('Maa Durga', 'table', 'warm', '16 cm', 'devotional', 'Goddess Durga with her many arms, for Navratri and every day.'),
        'GKD10084' => $lamp('Ganesh Ji', 'table', 'warm', '16 cm', 'devotional', 'A cheerful little Ganesh Ji with his modak.'),
        'GKD10085' => $lamp('Ram Lalla', 'table', 'warm', '9 cm', 'devotional', 'Ram Lalla standing tall, in the style of the Ayodhya idol.'),
        'GKD10086' => $lamp('Maa Yashoda and Krishna', 'table', 'warm', '16 cm', 'devotional', 'Maa Yashoda with baby Krishna in her arms.'),
        'GKD10088' => $lamp('Radha Krishna', 'table', 'warm', '16 cm', 'devotional', 'Radha and Krishna side by side, in fine line art.'),
        'GKD10089' => $lamp('Cute Krishna with Makhan Pot', 'plug', 'colour7', '11 cm', 'devotional', 'Little Krishna leaning on his makhan pot.'),
        'GKD10092' => $lamp('Shri Laxmi Yantra', 'box', 'warm', '11 cm', 'devotional', 'The Shri Laxmi Yantra, for a home or office pooja corner.'),
        'GKD10097' => $lamp('Sherawali Mata', 'table', 'warm', '13 cm', 'devotional', 'Sherawali Mata (Vaishno Devi) on her tiger.'),
        'GKD10098' => $lamp('Bal Krishna', 'box', 'warm', '11 cm', 'devotional', 'Little Bal Krishna playing his flute.'),
        'GKD10099' => $lamp('Lord Ganesha', 'table', 'warm', '13 cm', 'devotional', 'Lord Ganesha seated on a lotus, for Ganesh Chaturthi and every day.'),
        'GKD10104' => $lamp('Bal Krishna', 'plug', 'colour', '6 cm', 'devotional', 'Little Bal Krishna with his flute.'),
        'GKD10108' => $lamp('Bal Krishna and Bal Ganesh', 'box', 'warm', '11 cm', 'devotional', 'Little Krishna and little Ganesh together.'),
        'GKD10109' => $lamp('Lord Hanuman', 'plug', 'colour7', '11 cm', 'devotional', 'Lord Hanuman seated in devotion.'),

        // --- Anime and pop-culture lamps ---
        'GKD10008' => $lamp('Monkey D. Luffy Wanted Poster (One Piece)', 'table', 'warm', '16 cm', 'anime', 'Luffy\'s famous "Wanted: Dead or Alive" bounty poster from One Piece.'),
        'GKD10054' => $lamp('Itachi Uchiha (Naruto)', 'table', 'warm', '16 cm', 'anime', 'Itachi Uchiha among his crows, from Naruto.'),
        'GKD10061' => $lamp('Tanjiro Kamado (Demon Slayer)', 'table', 'warm', '16 cm', 'anime', 'Tanjiro Kamado mid-strike with his sword, from Demon Slayer.'),
        'GKD10064' => $lamp('Naruto', 'plug', 'colour7', '6 cm', 'anime', 'Naruto Uzumaki in his ninja gear.'),
        'GKD10065' => $lamp('Levi Ackerman (Attack on Titan)', 'table', 'colour16', '16 cm', 'anime', 'Levi Ackerman in flight with his blades, from Attack on Titan.'),
        'GKD10066' => $lamp('Satoru Gojo (Jujutsu Kaisen)', 'table', 'warm', '13 cm', 'anime', 'Satoru Gojo, from Jujutsu Kaisen.'),
        'GKD10068' => $lamp('Itachi Uchiha (Naruto)', 'table', 'warm', '16 cm', 'anime', 'Itachi Uchiha inside a bold triangle frame, from Naruto.'),
        'GKD10069' => $lamp('Monkey D. Luffy (One Piece)', 'table', 'warm', '16 cm', 'anime', 'Luffy throwing his famous punch, from One Piece.'),
        'GKD10070' => $lamp('Madara Uchiha (Naruto)', 'table', 'warm', '15.5 cm', 'anime', 'Madara Uchiha with his name in lights, from Naruto.'),
        'GKD10072' => $lamp('Zenitsu Agatsuma (Demon Slayer)', 'table', 'warm', '13 cm', 'anime', 'Zenitsu Agatsuma\'s thunder strike, from Demon Slayer.'),
        'GKD10073' => $lamp('Iron Man Helmet', 'table', 'warm', '16 cm', 'anime', 'The Iron Man helmet, in bold layered lines.'),
        'GKD10078' => $lamp('BTS Army Girl', 'table', 'warm', '16 cm', 'anime', 'A BTS Army girl in a cap, for K-pop fans.'),
        'GKD10079' => $lamp('Satoru Gojo (Jujutsu Kaisen)', 'table', 'warm', '16 cm', 'anime', 'Satoru Gojo, from Jujutsu Kaisen.'),
        'GKD10081' => $lamp('Roronoa Zoro (One Piece)', 'plug', 'colour', '6 cm', 'anime', 'Roronoa Zoro, from One Piece.'),
        'GKD10090' => $lamp('Monkey D. Luffy Wanted Poster (One Piece)', 'table', 'warm', '16 cm', 'anime', 'Luffy\'s "Wanted: Dead or Alive" bounty poster from One Piece.'),
        'GKD10091' => $lamp('Kakashi Hatake (Naruto)', 'table', 'warm', '16 cm', 'anime', 'Kakashi Hatake with his mask and headband, from Naruto.'),
        'GKD10093' => $lamp('BTS', 'plug', 'colour', '6 cm', 'anime', 'The BTS members together, for K-pop fans.'),
        'GKD10094' => $lamp('Sukuna (Jujutsu Kaisen)', 'plug', 'colour', '6 cm', 'anime', 'Ryomen Sukuna, from Jujutsu Kaisen.'),
        'GKD10095' => $lamp('Goku (Dragon Ball Z)', 'table', 'warm', '16 cm', 'anime', 'Goku in his fighting stance, from Dragon Ball Z.'),
        'GKD10096' => $lamp('Goku Kamehameha (Dragon Ball Z)', 'table', 'warm', '16 cm', 'anime', 'Goku firing his Kamehameha, from Dragon Ball Z.'),
        'GKD10100' => $lamp('Sukuna (Jujutsu Kaisen)', 'table', 'warm', '16 cm', 'anime', 'Ryomen Sukuna, from Jujutsu Kaisen.'),
        'GKD10102' => $lamp('Naruto', 'table', 'warm', '16 cm', 'anime', 'Naruto Uzumaki ready for battle.'),
        'GKD10103' => $lamp('BTS Army Girl', 'plug', 'colour', '6 cm', 'anime', 'A BTS Army girl in a cap, for K-pop fans.'),
        'GKD10106' => $lamp('Monkey D. Luffy (One Piece)', 'plug', 'colour', '11 cm', 'anime', 'Luffy throwing his famous punch, from One Piece.'),
        'GKD10107' => $lamp('Itachi Uchiha (Naruto)', 'plug', 'colour', '6 cm', 'anime', 'Itachi Uchiha inside a triangle frame, from Naruto.'),

        // --- Personalised lamps (made to order) ---
        'GKD10052' => $lamp('Personalised Couple Photo', 'table', 'warm', '9 cm', 'personalised', 'A small lamp with your couple photo and names.') + $personalise($names, $photo),
        'GKD10056' => $lamp('Personalised Couple Photo in Heart', 'table', 'warm', '16 cm', 'personalised', 'Your couple photo inside a heart, with both names joined by an infinity sign.') + $personalise($names, $photo),
        'GKD10082' => $lamp('Personalised Couple Photo', 'table', 'warm', '16 cm', 'personalised', 'Your couple photo in a rounded frame, with your names and a special date.') + $personalise($names, $date(false), $photo),
        'GKD10083' => $lamp('Personalised CA Name', 'table', 'warm', '16 cm', 'personalised', 'The CA India logo with your name and qualification, for chartered accountants and CA students.') + $personalise(
            ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'max' => 40, 'placeholder' => 'Rajesh Singh'],
            ['key' => 'qualification', 'label' => 'Qualification', 'type' => 'text', 'required' => false, 'max' => 40, 'placeholder' => 'B.Com (Hons.), CA'],
        ),
        'GKD10087' => $lamp('Personalised Heart with Names', 'table', 'warm', '8.5 cm', 'personalised', 'A heart with fairy-light lines, your two names and a date.') + $personalise($names, $date(false)),
        'GKD10101' => $lamp('Personalised Heart Ring Box', 'table', 'warm', '16 cm', 'personalised', 'A heart-shaped ring box with your two names, for engagements and anniversaries.') + $personalise($names),
        'GKD10105' => $lamp('Personalised Anniversary Photo', 'table', 'warm', '18 cm', 'personalised', 'Your couple photo in a floral arch, with "Happy Anniversary", your names and date.') + $personalise($names, $date(true), $photo),
        'GKD00110' => [
            'title' => 'Personalised Doctor Name Lamp with Heart – Warm White',
            'description' => 'An anatomical heart design with the doctor\'s name and speciality, etched into a clear acrylic panel that lights up from its LED base. A thoughtful gift for doctors on Doctors\' Day, a graduation or a new clinic.',
            'highlights' => ['Design: anatomical heart with name and speciality', 'Warm white light', 'Acrylic panel on an LED base', 'Made to order with the name and speciality you choose'],
        ] + $personalise(
            ['key' => 'name', 'label' => "Doctor's name", 'type' => 'text', 'required' => true, 'max' => 40, 'placeholder' => 'Dr. Neha Gupta'],
            ['key' => 'speciality', 'label' => 'Speciality', 'type' => 'text', 'required' => true, 'max' => 40, 'placeholder' => 'Cardiologist'],
        ),
        'GKD00111' => [
            'title' => 'Personalised Doctor Lamp with Photo and Heart – Warm White',
            'description' => 'The doctor\'s photo beside an anatomical heart, with their name and speciality, etched into a clear acrylic panel that lights up from its LED base. A personal gift for Doctors\' Day, a graduation or a new clinic.',
            'highlights' => ['Design: photo, anatomical heart, name and speciality', 'Warm white light', 'Acrylic panel on an LED base', 'Made to order with the photo, name and speciality you choose'],
        ] + $personalise(
            ['key' => 'name', 'label' => "Doctor's name", 'type' => 'text', 'required' => true, 'max' => 40, 'placeholder' => 'Dr. Neha Gupta'],
            ['key' => 'speciality', 'label' => 'Speciality', 'type' => 'text', 'required' => true, 'max' => 40, 'placeholder' => 'Cardiologist'],
            $photo,
        ),

        // --- Home and desk ---
        'GKD00112' => [
            'title' => 'Personalised Couple Name Plate for Home – MDF',
            'description' => 'A name plate for your front door with your two names, made from MDF with a patterned border. A warm welcome for guests and a lovely housewarming or wedding gift.',
            'highlights' => ['MDF name board with patterned border', 'Made to order with the names you choose', 'For the front door or entrance'],
        ] + $personalise($names),
        'GKD0013' => [
            'title' => 'Ship Wheel Pen Holder for Office Desk – Wooden Finish MDF',
            'description' => 'A pen stand shaped like a sailing ship, with a ship\'s wheel and anchor details, in a wooden-finish MDF. Keeps pens tidy and makes a handsome desk piece or office gift.',
            'highlights' => ['Ship-style design with ship\'s wheel and anchor', 'Wooden-finish MDF', 'Holds pens and pencils on an office or study desk'],
        ],

        // --- Khilauna toys ---
        'KHL1008' => $toy(
            'Lighthouse Tower Stacking Cups – Stack and Balance Toy',
            'Colourful cups that stack into a tall lighthouse tower or nest inside each other. Stacking and balancing them is a simple, fun way for little ones to explore sizes and colours.',
            ['Colourful stacking cups', 'Stack them tall or nest them together', 'Learning through play: sizes, colours, balance'],
        ),
        'KHL1004' => $toy(
            'Musical Crawling Crab – Rechargeable Moving Toy with Lights and Sound',
            'A cheerful crab that crawls along with lights and music, so babies want to follow it. It is rechargeable, so there are no batteries to keep buying.',
            ['Crawls along on its own', 'Lights and music', 'Rechargeable'],
        ),
        'KHL1002' => $toy(
            'Naughty Boy Water Spray Toy – Holi Pichkari',
            'A cheeky little boy figure that sprays water, made for Holi fun and summer play.',
            ['Sprays water', 'Made for Holi and summer play', 'Bright yellow outfit'],
        ),
        'KHL1006' => $toy(
            'ABC Alphabet Puzzle Mat – 36 Pieces',
            'Soft interlocking puzzle tiles with the alphabet in bright colours. Children learn their letters while fitting the pieces together, and the finished mat makes a colourful play area.',
            ['36 interlocking pieces', 'Alphabet letters in bright colours', 'Learn letters while you play'],
        ),
        'KHL1010' => $toy(
            'Baby Rattle Jhunjhuna – Easy-Grip Handle',
            'A colourful ball rattle with a looped handle that is easy for little hands to hold and shake.',
            ['Colourful ball rattle', 'Looped handle for small hands', 'Gentle rattle sound'],
        ),
        'KHL1003' => $toy(
            'Wobbly Bear Rattle – Tipping and Tumbling Toy',
            'A sunny yellow bear that wobbles and rocks back up when pushed, with a rattle inside. Babies love tipping it over and watching it come back.',
            ['Wobbles and rocks back upright', 'Rattle sound', 'Bright yellow bear'],
        ),
        'KHL1011' => $toy(
            'Soft Squeezy Fruit Toys for Babies – Set of 5',
            'Five soft, squeezable fruits in bright colours for little hands to squeeze, hold and name.',
            ['Set of 5 fruits', 'Soft and squeezable', 'Bright, realistic colours'],
        ),
        'KHL1005' => $toy(
            'Swirly Caterpillar Pull-Along Toy with String',
            'A colourful caterpillar on wheels that wiggles along as children pull its string. A happy companion for toddlers learning to walk.',
            ['Pull-along with string', 'Rolls on wheels', 'Colourful swirly segments'],
        ),
        'KHL1001' => $toy(
            'Pretend Play Makeup Kit Trolley for Girls',
            'A pink trolley case that opens into a pretend makeup kit, with a pull handle and wheels so it can be taken along on play dates.',
            ['Opens into a pretend makeup kit', 'Trolley with pull handle', 'For role play'],
        ),
        'KHL1009' => $toy(
            'Rocking Rings Stacking Toy with Smiley Top',
            'Bright rings that stack onto a rocking base, topped with a smiley face. Babies learn to match sizes and colours as they build.',
            ['Colourful stacking rings', 'Rocking base and smiley top', 'Learn sizes and colours'],
        ),
        'KHL1007' => $toy(
            'Giraffe Abacus – Wooden Counting Toy for Kids',
            'A wooden abacus with a friendly giraffe frame and rows of colourful beads, for counting and early maths.',
            ['Wooden frame shaped like a giraffe', 'Rows of colourful counting beads', 'Early counting and maths'],
        ),
    ],

    // The seller's photos for these show a different design than their title (also on originitems.com). Off sale
    // until the seller confirms which product each one really is.
    'hidden' => [
        'GKD10001', 'GKD10002', 'GKD10003', 'GKD10004', 'GKD10006', 'GKD10009', 'GKD10010', 'GKD10011', 'GKD10012',
        'GKD10013', 'GKD10014', 'GKD10015', 'GKD10016', 'GKD10017', 'GKD10018', 'GKD10019', 'GKD10020', 'GKD10021',
        'GKD10022', 'GKD10023', 'GKD10024', 'GKD10025', 'GKD10026', 'GKD10027', 'GKD10028', 'GKD10029', 'GKD10030',
        'GKD10031', 'GKD10032', 'GKD10033', 'GKD10034', 'GKD10035', 'GKD10036', 'GKD10037', 'GKD10038', 'GKD10039',
        'GKD10040', 'GKD10041', 'GKD10042', 'GKD10043', 'GKD10044', 'GKD10045', 'GKD10046', 'GKD10047', 'GKD10048',
        'GKD10049', 'GKD10050', 'GKD10051', 'GKD10053', 'GKD10055', 'GKD10057', 'GKD10058', 'GKD10059',
    ],

];

<?php

use App\CatalogImport\Sources\OriginItemsSource;

/*
 | Catalog import mapping for originitems.com. Run:
 |   php artisan catalog-import:run originitems            (dry run: imports inside a transaction, then undoes it)
 |   php artisan catalog-import:run originitems --apply
 |   php artisan catalog-import:rollback {run id}
 |
 | Another site gets its own file in config/catalog_import/ and its own CatalogSource class.
 */
return [
    'source' => OriginItemsSource::class,

    // Database connection the source reads (config/database.php "originitems", ORIGINITEMS_DB_* in .env)
    'connection' => env('ORIGINITEMS_DB_CONNECTION', 'originitems'),

    'images' => [
        // The old site's public folder on this machine or server; missing files are downloaded from base_url
        // (the default is where sellers-download.zip from the old site is extracted: {root}/uploads/media/sellers/...)
        'local_root' => env('ORIGINITEMS_IMAGE_ROOT', storage_path('app/imports/originitems/public')),
        'base_url' => env('ORIGINITEMS_IMAGE_URL', 'https://www.originitems.com/public'),
        // Smaller copies the old site keeps beside the photos
        'skip_suffixes' => ['-thumbnail'],
    ],

    /*
     | Source seller (vendors.id) => store slug of a seller here. Sellers are not created by the import: they need
     | real KYC (PAN, bank, GSTIN), so onboard them first. Products of an unmapped seller are skipped.
     */
    'sellers' => [
        // database/seeders/OriginItemsSellersSeeder.php creates these two. "?:" so a blank line in .env
        // (as in .env.example, which CI copies) still gets the default instead of an empty slug.
        '1' => env('ORIGINITEMS_SELLER_1') ?: 'origin-items', // Origin Items (brand Khilauna)
        '2' => env('ORIGINITEMS_SELLER_2'), // Pradeep Karn (no products)
        '4' => env('ORIGINITEMS_SELLER_4') ?: 'giftkidukan', // Giftkidukan (brand Giftkidukaan)
    ],

    /*
     | Brand name used here for a source brand (pages.id). Unlisted brands keep their source name.
     | The source spells this one "Giftkidukaan"; the business, its domain (giftkidukan.com) and every product
     | title say "Giftkidukan". Changing a name here renames the brand on the next run.
     */
    'brands' => [
        '90' => 'Giftkidukan',
    ],

    /*
     | Where each source category's products go. By default the source tree is rebuilt here: the category's
     | parents become categories and the category itself a vertical. Tax rates live on the vertical:
     | hsn and gst are required; products whose own HSN differs are listed in the report.
     | generic_name is the Legal Metrology "common or generic name" shown on the product page.
     */
    'categories' => [
        '77' => ['hsn' => '94051100', 'gst' => 18, 'generic_name' => 'Table Lamp'],       // 103 of 111 products; 6 have 94051900, 2 none
        '102' => ['hsn' => '9503', 'gst' => 5, 'generic_name' => 'Musical Toy'],
        '103' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Role Play Toy'],
        '104' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Baby Rattle'],
        '105' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Learning Toy'],     // source also uses 95030010 and 9503
        '106' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Stacking Toy'],
        '107' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Action Figure'],
        '108' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Pull Along Toy'],
        // The source has no HSN for these MDF items: DEMO 4421 (other articles of wood), to verify in admin
        '128' => ['hsn' => '4421', 'gst' => 18, 'generic_name' => 'Name Plate'],
        '132' => ['hsn' => '4421', 'gst' => 18, 'generic_name' => 'Pen Stand'],
    ],

    // Clean titles, descriptions and highlights by product SKU, and SKUs held back from sale (their source photos
    // show a different design than their title). Kept outside config so `config:cache` stays small.
    'content' => database_path('data/originitems-content.php'),

    'defaults' => [
        // approved: live straight away; pending: waits in the admin QC queue
        'qc_status' => env('ORIGINITEMS_QC_STATUS', 'approved'),
        // Every product is sold as one piece
        'net_quantity' => 1,
        'net_quantity_unit' => 'count',
        // Cap for stock that is a placeholder in the source (Giftkidukan lists 1000 of everything); null keeps it
        'max_stock' => env('ORIGINITEMS_MAX_STOCK'),
    ],
];

<?php

return [

    /*
    | From this date (Y-m-d, in the display timezone) a listing can only be sold once its seller has declared the
    | product (App\Catalog\Services\DeclarationService). Blank means existing listings keep selling while sellers
    | are reminded in My Products. New active listings need a declaration either way.
    */
    'declarations_required_from' => env('CATALOG_DECLARATIONS_REQUIRED_FROM'),

    /*
    | Most one customer may buy of one size in one order when the listing sets no limit of its own
    | (docs/prompts/product-form.md in the Sprynt root).
    */
    'max_per_order_default' => (int) env('CATALOG_MAX_PER_ORDER_DEFAULT', 8),

];

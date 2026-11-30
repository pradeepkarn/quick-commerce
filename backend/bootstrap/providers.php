<?php

use App\Branding\BrandingServiceProvider;
use App\Catalog\CatalogServiceProvider;
use App\Content\ContentServiceProvider;
use App\Coupons\CouponsServiceProvider;
use App\Exports\ExportsServiceProvider;
use App\Fees\FeesServiceProvider;
use App\Helpdesk\HelpdeskServiceProvider;
use App\Orders\OrdersServiceProvider;
use App\Payments\PaymentsServiceProvider;
use App\Pricing\PricingServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Returns\ReturnsServiceProvider;
use App\Reviews\ReviewsServiceProvider;
use App\Search\SearchServiceProvider;
use App\Sellers\SellersServiceProvider;
use App\Settlements\SettlementsServiceProvider;
use App\Shipping\ShippingServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    CatalogServiceProvider::class,
    OrdersServiceProvider::class,
    PaymentsServiceProvider::class,
    FeesServiceProvider::class,
    PricingServiceProvider::class,
    SellersServiceProvider::class,
    SettlementsServiceProvider::class,
    ShippingServiceProvider::class,
    ReturnsServiceProvider::class,
    BrandingServiceProvider::class,
    ContentServiceProvider::class,
    CouponsServiceProvider::class,
    ReviewsServiceProvider::class,
    SearchServiceProvider::class,
    HelpdeskServiceProvider::class,
    ExportsServiceProvider::class,
];

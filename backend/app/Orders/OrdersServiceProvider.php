<?php

namespace App\Orders;

use App\Coupons\Contracts\CustomerEligibilityInterface;
use App\Helpdesk\Contracts\CustomerOrderLookupInterface;
use App\Helpdesk\Contracts\SellerOrderLookupInterface;
use App\Orders\Adapters\HelpdeskCustomerOrderLookupAdapter;
use App\Orders\Adapters\HelpdeskSellerOrderLookupAdapter;
use App\Orders\Adapters\OrderCustomerEligibilityAdapter;
use App\Orders\Adapters\OrderDeliveredReviewEligibilityAdapter;
use App\Orders\Adapters\SettlementsSellerOrderReferenceAdapter;
use App\Reviews\Contracts\ReviewEligibilityInterface;
use App\Settlements\Contracts\SellerOrderReferenceLookupInterface;
use Illuminate\Support\ServiceProvider;

/**
 * App orders (customer_orders) as other modules see them: coupons, reviews, the help desk and settlement exports.
 */
class OrdersServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        CustomerEligibilityInterface::class => OrderCustomerEligibilityAdapter::class,
        ReviewEligibilityInterface::class => OrderDeliveredReviewEligibilityAdapter::class,
        CustomerOrderLookupInterface::class => HelpdeskCustomerOrderLookupAdapter::class,
        SellerOrderLookupInterface::class => HelpdeskSellerOrderLookupAdapter::class,
        SellerOrderReferenceLookupInterface::class => SettlementsSellerOrderReferenceAdapter::class,
    ];
}

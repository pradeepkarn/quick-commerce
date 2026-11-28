<?php

namespace App\Listeners;

use App\Marketing\MarketingConsents;
use App\Models\User;
use App\Orders\Events\OrderPlaced;
use App\Orders\Events\SellerOrderCancelled;
use App\Orders\Events\SellerOrderDelivered;
use Illuminate\Support\Facades\DB;

/**
 * Keeps an opted-in customer's order numbers current in Brevo (docs/prompts/brevo.md). Customers who never agreed to
 * offers are skipped.
 */
class RefreshMarketingContactOnOrderChange
{
    public function __construct(private readonly MarketingConsents $consents) {}

    public function handle(OrderPlaced|SellerOrderDelivered|SellerOrderCancelled $event): void
    {
        $userId = $event instanceof OrderPlaced
            ? $event->userId
            : DB::table('seller_orders')->join('orders', 'orders.id', '=', 'seller_orders.order_id')
                ->where('seller_orders.id', $event->sellerOrderId)->value('orders.user_id');

        $user = $userId ? User::whereKey((int) $userId)->first() : null;
        if ($user !== null) {
            $this->consents->refresh($user);
        }
    }
}

<?php

namespace App\Payments\Console;

use App\Orders\Services\AppOrderCancellation;
use App\Payments\Services\OnlinePaymentService;
use Illuminate\Console\Command;

class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'payments:expire-unpaid';

    protected $description = 'Cancel online orders left unpaid past the time set in Payment Settings, releasing their stock and coupons';

    public function handle(OnlinePaymentService $payments, AppOrderCancellation $appOrders): int
    {
        $this->info('Cancelled '.$payments->expireDue().' unpaid web order(s) and '.$appOrders->expireUnpaid().' unpaid app order(s).');

        return self::SUCCESS;
    }
}

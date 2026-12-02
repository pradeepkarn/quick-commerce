<?php

namespace App\Payments\Console;

use App\Orders\Services\AppOrderCancellation;
use Illuminate\Console\Command;

class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'payments:expire-unpaid';

    protected $description = 'Cancel online app orders left unpaid past the time set in Payment Settings, releasing their stock and coupons';

    public function handle(AppOrderCancellation $orders): int
    {
        $this->info('Cancelled '.$orders->expireUnpaid().' unpaid order(s).');

        return self::SUCCESS;
    }
}

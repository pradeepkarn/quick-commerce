<?php

namespace App\Payments\Console;

use App\Payments\Services\OnlinePaymentService;
use Illuminate\Console\Command;

class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'payments:expire-unpaid';

    protected $description = 'Cancel online orders left unpaid past the time set in Payment Settings, releasing their stock and coupons';

    public function handle(OnlinePaymentService $payments): int
    {
        $this->info('Cancelled '.$payments->expireDue().' unpaid order(s).');

        return self::SUCCESS;
    }
}

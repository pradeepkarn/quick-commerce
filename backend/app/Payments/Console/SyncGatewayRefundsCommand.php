<?php

namespace App\Payments\Console;

use App\Orders\Contracts\CustomerRefundServiceInterface;
use Illuminate\Console\Command;

class SyncGatewayRefundsCommand extends Command
{
    protected $signature = 'payments:sync-refunds';

    protected $description = 'Ask the payment gateway about refunds still in progress (in case a webhook was missed)';

    public function handle(CustomerRefundServiceInterface $refunds): int
    {
        $this->info('Updated '.$refunds->syncGatewayRefunds().' refund(s).');

        return self::SUCCESS;
    }
}

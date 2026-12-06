<?php

namespace App\Billing\Console;

use App\Billing\Services\SubscriptionPaymentService;
use Illuminate\Console\Command;

class ReconcileCommand extends Command
{
    protected $signature = 'billing:reconcile';

    protected $description = 'Check merchant subscriptions with Razorpay and fix anything a missed webhook left behind';

    public function handle(SubscriptionPaymentService $payments): int
    {
        $this->info('Fixed '.$payments->reconcile().' thing(s).');

        return self::SUCCESS;
    }
}

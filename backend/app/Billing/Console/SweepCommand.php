<?php

namespace App\Billing\Console;

use App\Billing\Services\BillingSweep;
use Illuminate\Console\Command;

class SweepCommand extends Command
{
    protected $signature = 'billing:sweep';

    protected $description = 'End trials and unpaid months, start grace periods, pause unpaid merchants and send reminders';

    public function handle(BillingSweep $sweep): int
    {
        $c = $sweep->run();
        $this->info("Payment due: {$c['past_due']}, paused: {$c['lapsed']}, cancelled: {$c['cancelled']}, reminders: {$c['reminders']}.");

        return self::SUCCESS;
    }
}

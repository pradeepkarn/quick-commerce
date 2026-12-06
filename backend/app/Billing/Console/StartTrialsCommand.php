<?php

namespace App\Billing\Console;

use App\Billing\Services\BillingService;
use Illuminate\Console\Command;

class StartTrialsCommand extends Command
{
    protected $signature = 'billing:start-trials';

    protected $description = 'Start the free trial for approved merchants that have no plan yet';

    public function handle(BillingService $billing): int
    {
        $this->info('Started '.$billing->startMissingTrials().' trial(s).');

        return self::SUCCESS;
    }
}

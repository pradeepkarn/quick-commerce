<?php

namespace App\Payments\Console;

use App\Payments\Services\PaymentReconciliationService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class ReconcilePaymentsCommand extends Command
{
    protected $signature = 'payments:reconcile {--date= : Day to check (YYYY-MM-DD, display timezone); default yesterday}';

    protected $description = "Check a day's online payments against the payment gateway's records";

    public function handle(PaymentReconciliationService $reconciliation): int
    {
        $timezone = (string) config('app.display_timezone', 'Asia/Kolkata');
        $option = $this->option('date');
        $day = is_string($option) && $option !== ''
            ? Carbon::createFromFormat('Y-m-d', $option, $timezone)
            : now($timezone)->subDay();

        if (! $day instanceof CarbonInterface) {
            $this->error('Give the date as YYYY-MM-DD.');

            return self::FAILURE;
        }

        try {
            $result = $reconciliation->reconcile($day);
        } catch (Throwable $e) {
            $this->warn('Skipped: '.$e->getMessage());

            return self::SUCCESS;
        }

        $this->info("{$result->for_date->toDateString()}: {$result->gateway_captured} captured at the gateway, {$result->matched} matched, ".count($result->issues).' issue(s).');

        return self::SUCCESS;
    }
}

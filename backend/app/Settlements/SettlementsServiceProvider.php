<?php

namespace App\Settlements;

use App\Settlements\Commands\CreateWeeklyPayoutBatchCommand;
use App\Settlements\Commands\IssueFeeInvoicesCommand;
use App\Settlements\Commands\ReleaseEligibleSettlementsCommand;
use App\Settlements\Contracts\PayoutServiceInterface;
use App\Settlements\Contracts\SellerLedgerServiceInterface;
use App\Settlements\Contracts\SellerMoneyOverviewInterface;
use App\Settlements\Contracts\SettlementServiceInterface;
use App\Settlements\Services\PayoutService;
use App\Settlements\Services\SellerLedgerService;
use App\Settlements\Services\SellerMoneyOverviewService;
use App\Settlements\Services\SettlementService;
use Illuminate\Support\ServiceProvider;

/**
 * What each seller is owed (settlements and the ledger), when it is released, and the weekly payouts.
 */
class SettlementsServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        SettlementServiceInterface::class => SettlementService::class,
        SellerLedgerServiceInterface::class => SellerLedgerService::class,
        PayoutServiceInterface::class => PayoutService::class,
        SellerMoneyOverviewInterface::class => SellerMoneyOverviewService::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/settlements.php', 'settlements');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ReleaseEligibleSettlementsCommand::class,
                CreateWeeklyPayoutBatchCommand::class,
                IssueFeeInvoicesCommand::class,
            ]);
        }
    }
}

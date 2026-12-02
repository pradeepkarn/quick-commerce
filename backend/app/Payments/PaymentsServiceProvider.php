<?php

namespace App\Payments;

use App\Payments\Console\ExpireUnpaidOrdersCommand;
use App\Payments\Services\PaymentGatewayManager;
use App\Payments\Services\PaymentSettingsService;
use Illuminate\Support\ServiceProvider;

/**
 * Payment gateways (cash on delivery, Razorpay), the settings in Admin → Payments, and the gateways' webhooks.
 */
class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/payments.php', 'payments');

        $this->app->singleton(PaymentGatewayManager::class);
        $this->app->singleton(PaymentSettingsService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes/payments.php');

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireUnpaidOrdersCommand::class]);
        }
    }
}

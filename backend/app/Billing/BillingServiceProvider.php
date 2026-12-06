<?php

namespace App\Billing;

use App\Billing\Console\ReconcileCommand;
use App\Billing\Console\StartTrialsCommand;
use App\Billing\Services\BillingService;
use App\Billing\Services\PlanLimits;
use App\Billing\Services\SubscriptionPaymentService;
use App\Payments\Contracts\SubscriptionWebhookHandlerInterface;
use Illuminate\Support\ServiceProvider;

/**
 * Merchant plans, trials and limits (docs/prompts/saas-billing.md). Plans and settings are edited in admin.
 */
class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BillingService::class);
        $this->app->singleton(PlanLimits::class);
        $this->app->singleton(SubscriptionPaymentService::class);
        // Razorpay "subscription.*" webhooks come in on the payments endpoint
        $this->app->bind(SubscriptionWebhookHandlerInterface::class, SubscriptionPaymentService::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([StartTrialsCommand::class, ReconcileCommand::class]);
        }
    }
}

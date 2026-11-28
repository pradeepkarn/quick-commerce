<?php

namespace App\Payments;

use App\Orders\Contracts\CancellationFeeLookupInterface;
use App\Orders\Models\SellerOrder;
use App\Payments\Console\CaptureHeldPaymentsCommand;
use App\Payments\Console\ExpireUnpaidOrdersCommand;
use App\Payments\Console\ReconcilePaymentsCommand;
use App\Payments\Console\SyncGatewayRefundsCommand;
use App\Payments\Contracts\GatewayRefundInterface;
use App\Payments\Contracts\PaymentMethodAvailabilityInterface;
use App\Payments\Services\CancellationFeeCalculator;
use App\Payments\Services\GatewayRefundService;
use App\Payments\Services\HeldPaymentCapture;
use App\Payments\Services\OnlinePaymentService;
use App\Payments\Services\PaymentGatewayManager;
use App\Payments\Services\PaymentSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/payments.php', 'payments');

        $this->app->singleton(PaymentGatewayManager::class);
        $this->app->singleton(PaymentSettingsService::class);
        $this->app->singleton(OnlinePaymentService::class);
        $this->app->bind(PaymentMethodAvailabilityInterface::class, PaymentSettingsService::class);
        $this->app->bind(GatewayRefundInterface::class, GatewayRefundService::class);
        $this->app->bind(CancellationFeeLookupInterface::class, CancellationFeeCalculator::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes/payments.php');

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireUnpaidOrdersCommand::class, SyncGatewayRefundsCommand::class, ReconcilePaymentsCommand::class, CaptureHeldPaymentsCommand::class]);
        }

        // Hold, then capture (docs/prompts/hold-capture.md): a package packed (or later) captures the order's held payment,
        // once the change is saved; a capture that fails never stops the seller, and payments:capture-held retries it
        SellerOrder::updated(function (SellerOrder $sellerOrder) {
            if ($sellerOrder->wasChanged('status') && in_array($sellerOrder->status, HeldPaymentCapture::PACKED_OR_LATER, true)) {
                $orderId = (string) $sellerOrder->order_id;
                DB::afterCommit(fn () => app(HeldPaymentCapture::class)->forOrder($orderId));
            }
        });
    }
}

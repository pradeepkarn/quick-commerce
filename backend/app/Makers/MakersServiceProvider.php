<?php

namespace App\Makers;

use App\Enums\ProductQcStatus;
use App\Makers\Console\ReleaseMakerPaymentsCommand;
use App\Makers\Models\Maker;
use App\Models\Product;
use App\Orders\Contracts\PackagePickupInterface;
use App\Orders\Events\OrderPlaced;
use App\Orders\Events\SellerOrderCancelled;
use App\Orders\Events\SellerOrderShipped;
use App\Returns\Events\ReturnReceived;
use App\Returns\Models\ReturnRequest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Artisan makers (docs/prompts/artisan-makers.md). While ARTISAN_MAKERS_ENABLED is off this adds nothing at all: no
 * pages, no admin menu, no listeners, no jobs. Nothing here ever calls a courier or other outside service.
 */
class MakersServiceProvider extends ServiceProvider
{
    public static function enabled(): bool
    {
        return (bool) config('makers.enabled', false);
    }

    /** The `maker` sign-in (A4a). Defined always (it does nothing without the maker pages), so config/auth.php stays as it is. */
    public function register(): void
    {
        self::registerGuard();
    }

    public static function registerGuard(): void
    {
        config([
            'auth.guards.maker' => ['driver' => 'session', 'provider' => 'makers'],
            'auth.providers.makers' => ['driver' => 'eloquent', 'model' => Maker::class],
        ]);
    }

    public function boot(): void
    {
        if (! self::enabled()) {
            return;
        }

        // After an order is placed: what each maker line owes (A2), then the purchase orders to makers (A3)
        Event::listen(OrderPlaced::class, fn (OrderPlaced $event) => $this->safely("order {$event->orderId}", function () use ($event) {
            $this->app->make(MakerProductService::class)->recordOrder($event->orderId);
            $this->app->make(MakerPurchaseService::class)->raiseForOrder($event->orderId);
        }));

        // The customer's package was cancelled: its purchase orders not yet sent are cancelled
        Event::listen(SellerOrderCancelled::class, fn (SellerOrderCancelled $event) => $this->safely("cancelled package {$event->sellerOrderId}",
            fn () => $this->app->make(MakerPurchaseService::class)->cancelForSellerOrder($event->sellerOrderId)));

        // A customer return reached us: makers' pieces go back to them as purchase returns
        Event::listen(ReturnReceived::class, fn (ReturnReceived $event) => $this->safely("return {$event->returnRequestId}", function () use ($event) {
            $return = ReturnRequest::with('items')->find($event->returnRequestId);
            if ($return !== null) {
                $this->app->make(MakerPurchaseService::class)->returnReceived(
                    $return->items->mapWithKeys(fn ($item) => [(int) $item->order_item_id => (int) $item->units])->all(),
                );
            }
        }));

        // A5c: makers who ship from their own address get their own packages, collected from them
        $this->app->bind(PackagePickupInterface::class, MakerPackagePickup::class);

        // A5c: a package the maker packed was picked up by the courier: the goods are bought then
        Event::listen(SellerOrderShipped::class, fn (SellerOrderShipped $event) => $this->safely("shipped package {$event->sellerOrderId}",
            fn () => $this->app->make(MakerPurchaseService::class)->shippedDirect($event->sellerOrderId)));

        // A5a: a maker's product finished by the seller goes live when admin approves it in product QC
        Product::updated(function (Product $product) {
            if ($product->wasChanged('qc_status') && $product->qc_status === ProductQcStatus::Approved) {
                $this->safely("product {$product->id}", fn () => $this->app->make(MakerSubmissionService::class)->productWentLive($product));
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ReleaseMakerPaymentsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('makers:release-payments')->dailyAt('06:30')->withoutOverlapping()->name('makers-release-payments');
        });

        if (! $this->app->routesAreCached()) {
            Route::group([], __DIR__.'/routes.php');
        }
    }

    /** A maker step that fails is logged and skipped: it never stops an order, a cancellation or a return. */
    protected function safely(string $what, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            Log::warning("Makers: skipped for {$what}: {$e->getMessage()}");
        }
    }
}

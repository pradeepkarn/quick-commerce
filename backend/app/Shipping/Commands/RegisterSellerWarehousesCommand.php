<?php

namespace App\Shipping\Commands;

use App\Sellers\Contracts\SellerPickupAddressLookupInterface;
use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Services\SellerWarehouseRegistry;
use Illuminate\Console\Command;
use Throwable;

class RegisterSellerWarehousesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shipping:sync-warehouses {--seller= : Optional specific seller profile ID}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Register or sync seller pickup addresses with active carrier';

    public function handle(
        CarrierManagerInterface $carrierManager,
        SellerPickupAddressLookupInterface $pickupAddressLookup,
        SellerWarehouseRegistry $warehouses,
    ): int {
        // One warehouse per courier account (each Ekart account keeps its own pickup addresses)
        $providers = $carrierManager->providersFor();

        $sellerOption = $this->option('seller');
        if ($sellerOption) {
            $addr = $pickupAddressLookup->getSellerPickupAddress((int) $sellerOption);
            $addresses = $addr ? collect([$addr]) : collect();
        } else {
            $addresses = $pickupAddressLookup->getAllActiveSellerPickupAddresses();
        }

        if ($addresses->isEmpty()) {
            $this->info('No seller pickup addresses found to sync.');

            return self::SUCCESS;
        }

        $this->info("Syncing {$addresses->count()} seller warehouse(s) with [".implode(', ', $providers).']...');
        $success = 0;
        $failed = 0;

        foreach ($providers as $provider) {
            foreach ($addresses as $address) {
                try {
                    $profile = $warehouses->register($address, $provider);
                    $alias = $profile->warehouse_alias;

                    if ($profile->is_registered) {
                        $success++;
                        $this->line("  ✓ [{$provider}] Registered: {$address->storeName} (Alias: {$alias})");
                    } else {
                        $failed++;
                        $this->warn("  ! [{$provider}] Failed: {$address->storeName} - {$profile->error_message}");
                    }
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("  ✗ [{$provider}] Error: {$address->storeName} - {$e->getMessage()}");
                }
            }
        }

        $this->info("Warehouse sync finished. Success: {$success}, Failed: {$failed}.");

        return self::SUCCESS;
    }
}

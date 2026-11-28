<?php

namespace App\Shipping\Services;

use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Contracts\ShippingCarrierInterface;
use App\Shipping\Drivers\EkartCarrierDriver;
use App\Shipping\Drivers\FakeCarrierDriver;
use App\Shipping\Drivers\ManualCarrierDriver;
use App\Shipping\Drivers\ShiprocketCarrierDriver;
use App\Shipping\Support\CarrierPriceQuote;
use App\Shipping\Support\ShippingZone;
use DomainException;
use Illuminate\Contracts\Foundation\Application;

class CarrierManager implements CarrierManagerInterface
{
    /** @var array<string, ShippingCarrierInterface> */
    protected array $drivers = [];

    protected ?string $activeDriver = null;

    public function __construct(
        protected Application $app,
    ) {}

    /**
     * A driver by provider name: 'ekart', 'ekart:{account}', 'shiprocket', 'manual' or 'fake'.
     */
    public function driver(?string $name = null): ShippingCarrierInterface
    {
        $driverName = $name ?: $this->getActiveDriverName();

        if (isset($this->drivers[$driverName])) {
            return $this->drivers[$driverName];
        }

        if (str_starts_with($driverName, 'ekart:')) {
            $instance = $this->ekartAccountDriver(substr($driverName, strlen('ekart:')));
        } else {
            $instance = match ($driverName) {
                'ekart' => $this->defaultEkartDriver(),
                'shiprocket' => new ShiprocketCarrierDriver(config('shipping.shiprocket', [])),
                'manual' => new ManualCarrierDriver,
                'fake' => new FakeCarrierDriver,
                default => throw new DomainException("Unsupported shipping carrier driver: [{$driverName}]"),
            };
        }

        $this->drivers[$driverName] = $instance;

        return $instance;
    }

    public function getActiveDriverName(): string
    {
        return $this->activeDriver ?: (string) config('shipping.default', 'ekart');
    }

    public function setActiveDriver(string $name): void
    {
        $this->activeDriver = $name;
    }

    public function setDriverInstance(string $name, ShippingCarrierInterface $instance): void
    {
        $this->drivers[$name] = $instance;
    }

    /**
     * Ekart accounts that can book new packages (those with a client ID), keyed by account.
     *
     * @return array<string, array<string, mixed>>
     */
    public function ekartAccounts(): array
    {
        $accounts = [];
        foreach ((array) config('shipping.ekart_accounts', []) as $key => $account) {
            if (is_array($account) && trim((string) ($account['client_id'] ?? '')) !== '') {
                $accounts[(string) $key] = $account;
            }
        }

        return $accounts;
    }

    public function providersFor(?string $name = null): array
    {
        $driverName = $name ?: $this->getActiveDriverName();

        if ($driverName === 'ekart') {
            $accounts = array_keys($this->ekartAccounts());
            if ($accounts !== []) {
                return array_map(fn (string $key) => 'ekart:'.$key, $accounts);
            }
        }

        return [$driverName];
    }

    public function quotesFor(
        int $chargeableWeightGrams,
        ?string $pickupPincode,
        ?string $pickupCity,
        string $deliveryPincode,
        ?string $deliveryCity,
        bool $isCod,
        int $codAmountPaise,
    ): array {
        $providers = $this->providersFor();

        $mode = (string) config('shipping.ekart_account_mode', 'cheapest');
        if ($mode !== '' && $mode !== 'cheapest' && in_array('ekart:'.$mode, $providers, true)) {
            $providers = ['ekart:'.$mode];
        }

        $accounts = (array) config('shipping.ekart_accounts', []);
        $zone = ShippingZone::between($pickupPincode, $pickupCity, $deliveryPincode, $deliveryCity);
        $rtoPercent = (float) config($isCod ? 'shipping.expected_rto_percent.cod' : 'shipping.expected_rto_percent.prepaid', 0);

        $quotes = [];
        foreach ($providers as $order => $provider) {
            $account = $accounts[substr($provider, strlen('ekart:'))] ?? null;
            if (! str_starts_with($provider, 'ekart:') || ! is_array($account) || empty($account['pricing'])) {
                $quotes[] = [$order, new CarrierPriceQuote($provider, $provider, $zone, 0, 0, 0)];

                continue;
            }

            $quotes[] = [$order, CarrierPriceQuote::fromPricing(
                provider: $provider,
                label: (string) ($account['label'] ?? $provider),
                pricing: (array) $account['pricing'],
                chargeableWeightGrams: $chargeableWeightGrams,
                zone: $zone,
                isCod: $isCod,
                codAmountPaise: $codAmountPaise,
                expectedRtoPercent: $rtoPercent,
            )];
        }

        // Cheapest first; a tie keeps the order of the accounts in config
        usort($quotes, fn (array $a, array $b) => [$a[1]->totalPaise(), $a[0]] <=> [$b[1]->totalPaise(), $b[0]]);

        return array_map(fn (array $q) => $q[1], $quotes);
    }

    protected function ekartAccountDriver(string $key): EkartCarrierDriver
    {
        $account = config("shipping.ekart_accounts.{$key}");
        if (! is_array($account)) {
            throw new DomainException("Unknown Ekart account [{$key}]. Add it to shipping.ekart_accounts.");
        }

        return new EkartCarrierDriver([...(array) config('shipping.ekart', []), ...$account, 'account' => $key]);
    }

    /**
     * The single EKART_* login; without one, the first Ekart account (pincode checks need a working login).
     */
    protected function defaultEkartDriver(): EkartCarrierDriver
    {
        $accounts = $this->ekartAccounts();
        if (trim((string) config('shipping.ekart.client_id', '')) === '' && $accounts !== []) {
            return $this->ekartAccountDriver((string) array_key_first($accounts));
        }

        return new EkartCarrierDriver(config('shipping.ekart', []));
    }
}

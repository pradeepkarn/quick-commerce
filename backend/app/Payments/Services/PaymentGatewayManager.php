<?php

namespace App\Payments\Services;

use App\Payments\Contracts\PaymentGatewayInterface;
use InvalidArgumentException;

/**
 * Resolves gateway drivers from config/payments.php.
 */
class PaymentGatewayManager
{
    /**
     * @var array<string, PaymentGatewayInterface>
     */
    private array $resolved = [];

    public function has(string $code): bool
    {
        return array_key_exists($code, $this->drivers());
    }

    public function get(string $code): PaymentGatewayInterface
    {
        if (isset($this->resolved[$code])) {
            return $this->resolved[$code];
        }

        $class = $this->drivers()[$code] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException("Unknown payment gateway [{$code}].");
        }

        $driver = app($class);
        if (! $driver instanceof PaymentGatewayInterface) {
            throw new InvalidArgumentException("Payment gateway [{$code}] must implement ".PaymentGatewayInterface::class.'.');
        }

        return $this->resolved[$code] = $driver;
    }

    /**
     * @return list<PaymentGatewayInterface>
     */
    public function online(): array
    {
        $online = [];
        foreach (array_keys($this->drivers()) as $code) {
            $driver = $this->get($code);
            if ($driver->isOnline()) {
                $online[] = $driver;
            }
        }

        return $online;
    }

    /**
     * @return array<string, class-string>
     */
    private function drivers(): array
    {
        /** @var array<string, class-string> */
        return (array) config('payments.drivers', []);
    }
}

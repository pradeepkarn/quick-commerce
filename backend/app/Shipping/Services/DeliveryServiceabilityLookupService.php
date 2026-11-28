<?php

namespace App\Shipping\Services;

use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Contracts\DeliveryServiceabilityLookupInterface;
use App\Shipping\DTOs\CodValidationResultDto;
use App\Shipping\DTOs\ServiceabilityResultDto;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DeliveryServiceabilityLookupService implements DeliveryServiceabilityLookupInterface
{
    public function __construct(
        protected CarrierManagerInterface $carrierManager,
    ) {}

    public function checkPincodeServiceability(string $pincode, ?string $pickupPincode = null): ServiceabilityResultDto
    {
        $cleanPincode = preg_replace('/\D/', '', $pincode);
        if (empty($cleanPincode)) {
            return new ServiceabilityResultDto(
                serviceable: false,
                codAvailable: false,
                maxCodAmountPaise: 0,
                errorMessage: 'Invalid pincode provided.',
            );
        }

        $cleanPickup = $pickupPincode !== null ? (string) preg_replace('/\D/', '', $pickupPincode) : '';
        $cacheKey = "shipping_serviceability_{$cleanPincode}_".($cleanPickup !== '' ? $cleanPickup : 'all');

        $cached = Cache::get($cacheKey);
        if ($cached instanceof ServiceabilityResultDto) {
            return $cached;
        }

        try {
            $result = $this->carrierManager->driver()->checkServiceability($cleanPincode, $cleanPickup !== '' ? $cleanPickup : null);
        } catch (\Throwable $e) {
            Log::warning('Carrier serviceability timeout or error (failing open)', [
                'pincode' => $cleanPincode,
                'error' => $e->getMessage(),
            ]);

            $result = new ServiceabilityResultDto(
                serviceable: true,
                codAvailable: true,
                maxCodAmountPaise: 4999900,
                errorMessage: $e->getMessage(),
            );
        }

        // A real answer is kept for hours; a failed check (carrier down, login expired) only briefly, so it is retried soon
        $failedCheck = $result->serviceable && $result->errorMessage !== null;
        $ttl = $failedCheck ? now()->addMinutes(5) : now()->addHours((int) config('shipping.serviceability_cache_ttl_hours', 4));
        Cache::put($cacheKey, $result, $ttl);

        return $result;
    }

    public function validatePackageCodLimits(array $packages): CodValidationResultDto
    {
        $reasons = [];
        $deliveryReasons = [];
        $carrierHardLimitInr = (int) config('shipping.cod_max_limit_inr', 49999);

        foreach ($packages as $pkg) {
            $sellerName = $pkg['seller_store_name'];
            $deliveryPincode = $pkg['delivery_pincode'];
            $pickupPincode = $pkg['pickup_pincode'] ?? null;
            $codAmountPaise = $pkg['cod_amount_paise'];
            $codAmountInr = (int) ceil($codAmountPaise / 100);

            $serviceability = $this->checkPincodeServiceability($deliveryPincode, $pickupPincode);

            if (! $serviceability->serviceable) {
                $reason = "Delivery is unavailable to pincode {$deliveryPincode} for package from '{$sellerName}'";
                $reasons[] = $reason;
                $deliveryReasons[] = $reason;

                continue;
            }

            if (! $serviceability->codAvailable) {
                $reasons[] = "Cash on Delivery is unavailable at pincode {$deliveryPincode} for package from '{$sellerName}'";

                continue;
            }

            $pincodeMaxCodInr = (int) ($serviceability->maxCodAmountPaise > 0
                ? floor($serviceability->maxCodAmountPaise / 100)
                : $carrierHardLimitInr);

            $effectiveLimitInr = min($pincodeMaxCodInr, $carrierHardLimitInr);

            if ($codAmountInr > $effectiveLimitInr) {
                $formattedAmount = number_format($codAmountInr);
                $formattedLimit = number_format($effectiveLimitInr);
                $reasons[] = "Package from '{$sellerName}' amount (₹{$formattedAmount}) exceeds maximum COD limit (₹{$formattedLimit}) for pincode {$deliveryPincode}";
            }
        }

        return new CodValidationResultDto(
            isAvailable: empty($reasons),
            failureReasons: $reasons,
            deliveryReasons: $deliveryReasons,
        );
    }
}

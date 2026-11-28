<?php

namespace App\Shipping\Services;

use App\Sellers\DTOs\SellerPickupAddressDto;
use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Models\SellerShippingProfile;
use DomainException;
use Illuminate\Database\Eloquent\Collection;

/**
 * Courier warehouses, one per seller, courier and pickup address (docs/prompts/seller-snapshot.md). An order is
 * collected from the address saved on it, so a seller who moved still has old orders picked up where they were
 * placed. The seller's first address keeps the courier driver's usual warehouse name (WH-{seller id}); each
 * other address gets that name plus "-" and the first 8 characters of its fingerprint.
 */
class SellerWarehouseRegistry
{
    public function __construct(
        protected CarrierManagerInterface $carrierManager,
    ) {}

    /**
     * The warehouse name to book this address under, registering it with the courier the first time.
     *
     * @throws DomainException when the courier has not accepted the address (yet)
     */
    public function ensureRegistered(SellerPickupAddressDto $address, string $provider): string
    {
        $profile = $this->find($address, $provider);

        if ($profile && $profile->registration_status === 'pending_verification') {
            throw new DomainException("Pickup address for seller ID {$address->sellerProfileId} is pending phone/OTP verification with the courier. Ready to ship is blocked.");
        }

        if ($profile && $profile->is_registered && $profile->registration_status === 'registered') {
            return $profile->warehouse_alias;
        }

        $profile = $this->register($address, $provider);

        if ($profile->registration_status === 'pending_verification') {
            throw new DomainException("Pickup address for seller ID {$address->sellerProfileId} is pending phone/OTP verification with the courier. Ready to ship is blocked.");
        }

        if (! $profile->is_registered) {
            throw new DomainException("Pickup address for seller '{$address->storeName}' is not registered with the courier: ".($profile->error_message ?? 'Registration pending'));
        }

        return $profile->warehouse_alias;
    }

    /**
     * Register (or register again) this address with the courier and record the result.
     */
    public function register(SellerPickupAddressDto $address, string $provider): SellerShippingProfile
    {
        $fingerprint = $address->fingerprint();
        $alias = $this->aliasFor($address, $provider, $fingerprint);

        $res = $this->carrierManager->driver($provider)->registerPickupAddress($alias !== null ? $address->withAlias($alias) : $address);

        $statusText = $res->rawResponse['status_text'] ?? ($res->success ? 'registered' : 'failed');

        return SellerShippingProfile::updateOrCreate(
            ['seller_profile_id' => $address->sellerProfileId, 'provider' => $provider, 'address_hash' => $fingerprint],
            [
                'warehouse_alias' => $res->alias ?: ($alias ?? 'WH-'.$address->sellerProfileId),
                'is_registered' => $res->success,
                'registration_status' => $statusText,
                'phone_verified' => (bool) ($res->rawResponse['phone_verified'] ?? ($res->success && $statusText === 'registered')),
                'last_registered_at' => now(),
                'error_message' => $res->success ? null : $res->message,
                'pincode' => (int) preg_replace('/\D/', '', $address->postalCode),
            ],
        );
    }

    /**
     * Every courier warehouse recorded for a seller (all accounts, current and earlier pickup addresses).
     *
     * @return Collection<int, SellerShippingProfile>
     */
    public function forSeller(int $sellerProfileId): Collection
    {
        return SellerShippingProfile::where('seller_profile_id', $sellerProfileId)
            ->orderBy('provider')
            ->latest('updated_at')
            ->get();
    }

    /**
     * The pickup addresses the courier itself has on file for this seller (warehouse names WH-{id} and
     * WH-{id}-{fingerprint}), read live from the courier account. Admin only: it calls the courier API.
     *
     * @return list<array<string, mixed>>
     */
    public function courierAddresses(int $sellerProfileId, string $provider): array
    {
        $root = 'WH-'.$sellerProfileId;
        $driver = $this->carrierManager->driver($provider);

        // A login problem is reported as such, not as "no addresses"
        if (method_exists($driver, 'getAccessToken')) {
            $driver->getAccessToken();
        }

        return array_values(array_filter(
            $driver->getRegisteredAddresses(),
            function ($address) use ($root): bool {
                $alias = (string) ($address['alias'] ?? $address['pickup_location'] ?? '');

                return $alias === $root || str_starts_with($alias, $root.'-');
            },
        ));
    }

    public function find(SellerPickupAddressDto $address, string $provider): ?SellerShippingProfile
    {
        return SellerShippingProfile::where('seller_profile_id', $address->sellerProfileId)
            ->where('provider', $provider)
            ->where('address_hash', $address->fingerprint())
            ->first();
    }

    /**
     * Null for a seller's first address: the driver names it as it always has.
     */
    protected function aliasFor(SellerPickupAddressDto $address, string $provider, string $fingerprint): ?string
    {
        $existing = SellerShippingProfile::where('seller_profile_id', $address->sellerProfileId)
            ->where('provider', $provider)
            ->get(['address_hash', 'warehouse_alias']);

        $same = $existing->firstWhere('address_hash', $fingerprint);
        if ($same) {
            return $same->warehouse_alias;
        }

        if ($existing->isEmpty()) {
            return null;
        }

        // Another address of this seller: the first warehouse's name, told apart by this address's fingerprint
        $first = (string) $existing->sortBy('warehouse_alias')->first()?->warehouse_alias;
        $root = (string) preg_replace('/-[0-9a-f]{8}$/', '', $first);

        return $root.'-'.substr($fingerprint, 0, 8);
    }
}

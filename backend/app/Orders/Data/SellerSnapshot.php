<?php

namespace App\Orders\Data;

use App\Models\SellerProfile;
use App\Sellers\DTOs\SellerPickupAddressDto;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * The seller's details as they were when an order was placed (docs/prompts/seller-snapshot.md). An order carries
 * its own copy, so later profile edits never change its invoice, tax reports, courier booking or pages.
 *
 * This is the only place that decides what is copied. Add a field here and bump VERSION; readers use this class,
 * never the stored JSON. Bank details are deliberately left out: payouts use the seller's current verified account.
 */
final readonly class SellerSnapshot
{
    public const VERSION = 1;

    public function __construct(
        public int $sellerProfileId,
        public string $storeName,
        public ?string $storeSlug,
        public ?string $legalName,
        public ?string $businessType,
        public ?string $gstin,
        public ?string $pan,
        public ?string $email,
        public ?string $phone,
        public SellerPickupSnapshot $pickup,
        public ?CarbonInterface $takenAt,
        public int $version = self::VERSION,
    ) {}

    public static function fromProfile(SellerProfile $seller): self
    {
        $seller->loadMissing('user');

        return new self(
            sellerProfileId: (int) $seller->id,
            storeName: (string) $seller->store_name,
            storeSlug: $seller->store_slug,
            legalName: $seller->legal_name ?: null,
            businessType: $seller->business_type ?: null,
            gstin: $seller->gstin ?: null,
            pan: $seller->pan ?: null,
            email: $seller->user->email ?: ($seller->support_email ?: null),
            phone: $seller->support_phone ?: ($seller->user->phone ?: null),
            pickup: new SellerPickupSnapshot(
                line1: (string) $seller->pickup_address_line1,
                line2: $seller->pickup_address_line2 ?: null,
                city: (string) $seller->pickup_city,
                state: (string) $seller->pickup_state,
                postalCode: (string) $seller->pickup_postal_code,
                country: $seller->pickup_country ?: 'India',
            ),
            takenAt: now(),
        );
    }

    /**
     * The stored form. PAN stays encrypted at rest, as it is on the profile.
     *
     * @return array<string, mixed>
     */
    public function toStorage(): array
    {
        return [
            'version' => $this->version,
            'seller_profile_id' => $this->sellerProfileId,
            'store_name' => $this->storeName,
            'store_slug' => $this->storeSlug,
            'legal_name' => $this->legalName,
            'business_type' => $this->businessType,
            'gstin' => $this->gstin,
            'pan' => $this->pan !== null ? Crypt::encryptString($this->pan) : null,
            'email' => $this->email,
            'phone' => $this->phone,
            'pickup' => $this->pickup->toArray(),
            'taken_at' => $this->takenAt?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStorage(array $data): self
    {
        $pan = null;
        if (filled($data['pan'] ?? null)) {
            try {
                $pan = Crypt::decryptString((string) $data['pan']);
            } catch (DecryptException) {
                $pan = null;
            }
        }

        return new self(
            sellerProfileId: (int) ($data['seller_profile_id'] ?? 0),
            storeName: (string) ($data['store_name'] ?? ''),
            storeSlug: $data['store_slug'] ?? null,
            legalName: $data['legal_name'] ?? null,
            businessType: $data['business_type'] ?? null,
            gstin: $data['gstin'] ?? null,
            pan: $pan,
            email: $data['email'] ?? null,
            phone: $data['phone'] ?? null,
            pickup: SellerPickupSnapshot::fromArray(is_array($data['pickup'] ?? null) ? $data['pickup'] : []),
            takenAt: filled($data['taken_at'] ?? null) ? Carbon::parse((string) $data['taken_at']) : null,
            version: (int) ($data['version'] ?? self::VERSION),
        );
    }

    public function withPickup(SellerPickupSnapshot $pickup): self
    {
        return new self(
            $this->sellerProfileId, $this->storeName, $this->storeSlug, $this->legalName, $this->businessType,
            $this->gstin, $this->pan, $this->email, $this->phone, $pickup, $this->takenAt, $this->version,
        );
    }

    /**
     * The supplier block printed on the tax invoice and its credit notes.
     *
     * @return array{legal_name: string, gstin: string|null, address: string, state: string|null}
     */
    public function supplier(): array
    {
        return [
            'legal_name' => (string) ($this->legalName ?: $this->storeName),
            'gstin' => $this->gstin,
            'address' => $this->pickup->oneLine(),
            'state' => $this->pickup->state !== '' ? $this->pickup->state : null,
        ];
    }

    /**
     * The pickup address as the courier modules expect it, for registering a warehouse for this exact address.
     */
    public function pickupAddressDto(): SellerPickupAddressDto
    {
        return new SellerPickupAddressDto(
            sellerProfileId: $this->sellerProfileId,
            // Shipping from someone on the seller's behalf (a maker): the courier asks for and calls them
            storeName: $this->pickup->contactName ?? $this->storeName,
            phone: (string) ($this->pickup->contactPhone ?? $this->phone),
            email: $this->email,
            addressLine1: $this->pickup->line1,
            addressLine2: $this->pickup->line2,
            city: $this->pickup->city,
            state: $this->pickup->state,
            postalCode: $this->pickup->postalCode,
            country: $this->pickup->country,
            gstin: $this->gstin,
        );
    }
}

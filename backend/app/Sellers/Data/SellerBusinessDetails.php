<?php

namespace App\Sellers\Data;

use App\Models\SellerProfile;

/**
 * The business details a seller can change only after an admin unlocks them (docs/prompts/seller-snapshot.md).
 * Email (the login) and the store web address are never part of it.
 */
final readonly class SellerBusinessDetails
{
    /**
     * Profile columns, in the order the change history lists them.
     */
    public const FIELDS = [
        'legal_name', 'business_type', 'pan', 'gstin',
        'bank_account_holder', 'bank_account_number', 'ifsc',
        'pickup_address_line1', 'pickup_address_line2', 'pickup_city', 'pickup_state', 'pickup_postal_code',
    ];

    public const BANK_FIELDS = ['bank_account_holder', 'bank_account_number', 'ifsc'];

    public function __construct(
        public string $legalName,
        public string $businessType,
        public string $pan,
        public ?string $gstin,
        public string $bankAccountHolder,
        public string $bankAccountNumber,
        public string $ifsc,
        public string $pickupLine1,
        public ?string $pickupLine2,
        public string $pickupCity,
        public string $pickupState,
        public string $pickupPostalCode,
    ) {}

    /**
     * From form input, tidied: trimmed, codes in capitals without spaces, blanks as null.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input): self
    {
        $text = fn (string $key): string => trim((string) ($input[$key] ?? ''));
        $code = fn (string $key): string => strtoupper(str_replace(' ', '', $text($key)));

        return new self(
            legalName: $text('legal_name'),
            businessType: $text('business_type'),
            pan: $code('pan'),
            gstin: $code('gstin') !== '' ? $code('gstin') : null,
            bankAccountHolder: $text('bank_account_holder'),
            bankAccountNumber: str_replace(' ', '', $text('bank_account_number')),
            ifsc: $code('ifsc'),
            pickupLine1: $text('pickup_address_line1'),
            pickupLine2: $text('pickup_address_line2') !== '' ? $text('pickup_address_line2') : null,
            pickupCity: $text('pickup_city'),
            pickupState: $text('pickup_state'),
            pickupPostalCode: $text('pickup_postal_code'),
        );
    }

    public static function fromProfile(SellerProfile $profile): self
    {
        return self::fromArray($profile->only(self::FIELDS));
    }

    /**
     * @return array<string, string|null> profile column => value
     */
    public function toArray(): array
    {
        return [
            'legal_name' => $this->legalName,
            'business_type' => $this->businessType,
            'pan' => $this->pan,
            'gstin' => $this->gstin,
            'bank_account_holder' => $this->bankAccountHolder,
            'bank_account_number' => $this->bankAccountNumber,
            'ifsc' => $this->ifsc,
            'pickup_address_line1' => $this->pickupLine1,
            'pickup_address_line2' => $this->pickupLine2,
            'pickup_city' => $this->pickupCity,
            'pickup_state' => $this->pickupState,
            'pickup_postal_code' => $this->pickupPostalCode,
        ];
    }

    /**
     * Fields whose value differs from $before.
     *
     * @return list<string>
     */
    public function changedFrom(self $before): array
    {
        $old = $before->toArray();
        $new = $this->toArray();

        return array_values(array_filter(self::FIELDS, fn (string $field) => (string) $old[$field] !== (string) $new[$field]));
    }

    public static function label(string $field): string
    {
        return match ($field) {
            'legal_name' => 'Legal name',
            'business_type' => 'Business type',
            'pan' => 'PAN',
            'gstin' => 'GSTIN',
            'bank_account_holder' => 'Account holder',
            'bank_account_number' => 'Account number',
            'ifsc' => 'IFSC',
            'pickup_address_line1' => 'Pickup address line 1',
            'pickup_address_line2' => 'Pickup address line 2',
            'pickup_city' => 'Pickup city',
            'pickup_state' => 'Pickup state',
            'pickup_postal_code' => 'Pickup PIN code',
            default => $field,
        };
    }
}

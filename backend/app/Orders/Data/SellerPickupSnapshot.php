<?php

namespace App\Orders\Data;

use App\Sellers\Support\PickupAddressFingerprint;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * A pickup address on an order. Its fingerprint identifies the address, so a courier warehouse is registered once
 * per seller and address (not once per seller), and old orders are still collected from where they were placed.
 *
 * A package that ships from someone else on the seller's behalf (an artisan maker, docs/prompts/artisan-makers.md
 * A5c) also carries who the courier asks for and calls there; the phone is stored encrypted.
 */
final readonly class SellerPickupSnapshot
{
    public function __construct(
        public string $line1,
        public ?string $line2,
        public string $city,
        public string $state,
        public string $postalCode,
        public string $country = 'India',
        public ?string $contactName = null,
        public ?string $contactPhone = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            line1: (string) ($data['line1'] ?? ''),
            line2: filled($data['line2'] ?? null) ? (string) $data['line2'] : null,
            city: (string) ($data['city'] ?? ''),
            state: (string) ($data['state'] ?? ''),
            postalCode: (string) ($data['postal_code'] ?? ''),
            country: filled($data['country'] ?? null) ? (string) $data['country'] : 'India',
            contactName: filled($data['contact_name'] ?? null) ? (string) $data['contact_name'] : null,
            contactPhone: self::decryptPhone($data['contact_phone'] ?? null),
        );
    }

    private static function decryptPhone(mixed $stored): ?string
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @return array{line1: string, line2: string|null, city: string, state: string, postal_code: string, country: string, fingerprint: string, contact_name?: string, contact_phone?: string}
     */
    public function toArray(): array
    {
        $data = [
            'line1' => $this->line1,
            'line2' => $this->line2,
            'city' => $this->city,
            'state' => $this->state,
            'postal_code' => $this->postalCode,
            'country' => $this->country,
            'fingerprint' => $this->fingerprint(),
        ];
        if (filled($this->contactName)) {
            $data['contact_name'] = (string) $this->contactName;
        }
        if (filled($this->contactPhone)) {
            $data['contact_phone'] = Crypt::encryptString((string) $this->contactPhone);
        }

        return $data;
    }

    public function oneLine(): string
    {
        return collect([$this->line1, $this->line2, $this->city, $this->state, $this->postalCode])
            ->filter(fn ($part) => filled($part))
            ->join(', ');
    }

    /**
     * The same address always gives the same fingerprint, whatever its spacing or letter case.
     */
    public function fingerprint(): string
    {
        return self::fingerprintOf($this->line1, $this->line2, $this->city, $this->state, $this->postalCode, $this->country);
    }

    public static function fingerprintOf(?string ...$parts): string
    {
        return PickupAddressFingerprint::of(...$parts);
    }
}

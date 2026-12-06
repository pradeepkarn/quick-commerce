<?php

namespace App\Geo\DTOs;

/** An address as the apps show it (ReverseGeocodeResponse / PlaceDetail in packages/types). */
final readonly class GeoAddress
{
    public function __construct(
        public string $title,
        public string $formatted,
        public string $city,
        public string $state,
        public string $postalCode,
        public ?float $lat = null,
        public ?float $lng = null,
    ) {}

    /** @return array{title: string, formatted: string, city: string, state: string, postalCode: string, location?: array{lat: float, lng: float}} */
    public function toArray(bool $withLocation = false): array
    {
        $data = [
            'title' => $this->title,
            'formatted' => $this->formatted,
            'city' => $this->city,
            'state' => $this->state,
            'postalCode' => $this->postalCode,
        ];
        if ($withLocation && $this->lat !== null && $this->lng !== null) {
            $data['location'] = ['lat' => $this->lat, 'lng' => $this->lng];
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['title'], (string) $data['formatted'], (string) $data['city'], (string) $data['state'], (string) $data['postalCode'],
            isset($data['location']['lat']) ? (float) $data['location']['lat'] : null,
            isset($data['location']['lng']) ? (float) $data['location']['lng'] : null,
        );
    }
}

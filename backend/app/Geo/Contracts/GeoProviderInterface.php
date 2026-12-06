<?php

namespace App\Geo\Contracts;

use App\Geo\DTOs\GeoAddress;
use App\Geo\DTOs\GeoSuggestion;
use App\Geo\Exceptions\GeoUnavailable;

/**
 * A maps provider (Ola Maps today). Answers in our own shapes so the provider can be swapped by config.
 */
interface GeoProviderInterface
{
    /** @throws GeoUnavailable */
    public function reverse(float $lat, float $lng): ?GeoAddress;

    /**
     * @return list<GeoSuggestion>
     *
     * @throws GeoUnavailable
     */
    public function autocomplete(string $query, ?float $lat = null, ?float $lng = null): array;

    /** The address and point of a suggestion, or null when the id is unknown. @throws GeoUnavailable */
    public function place(string $placeId): ?GeoAddress;
}

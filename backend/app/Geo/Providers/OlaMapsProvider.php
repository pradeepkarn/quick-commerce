<?php

namespace App\Geo\Providers;

use App\Geo\Contracts\GeoProviderInterface;
use App\Geo\DTOs\GeoAddress;
use App\Geo\DTOs\GeoSuggestion;
use App\Geo\Exceptions\GeoUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Ola Maps (Krutrim) Places API: reverse-geocode, autocomplete and details. Its answers use Google-style
 * results / predictions / address_components, which this class reads into our own shapes.
 */
class OlaMapsProvider implements GeoProviderInterface
{
    public function __construct(
        private readonly ?string $key,
        private readonly string $baseUrl,
        private readonly int $timeout,
        private readonly int $biasRadius,
    ) {}

    public function reverse(float $lat, float $lng): ?GeoAddress
    {
        $body = $this->get('/places/v1/reverse-geocode', ['latlng' => $lat.','.$lng]);
        $first = $body['results'][0] ?? null;

        return is_array($first) ? $this->address($first, $lat, $lng) : null;
    }

    public function autocomplete(string $query, ?float $lat = null, ?float $lng = null): array
    {
        $params = ['input' => $query];
        if ($lat !== null && $lng !== null) {
            $params['location'] = $lat.','.$lng;
            $params['radius'] = $this->biasRadius;
        }

        $out = [];
        foreach ((array) ($this->get('/places/v1/autocomplete', $params)['predictions'] ?? []) as $p) {
            if (! is_array($p) || empty($p['place_id'])) {
                continue;
            }
            $main = trim((string) ($p['structured_formatting']['main_text'] ?? ''));
            $secondary = trim((string) ($p['structured_formatting']['secondary_text'] ?? ''));
            $description = trim((string) ($p['description'] ?? ''));
            if ($main === '') {
                [$main, $secondary] = $this->split($description);
            }
            $out[] = new GeoSuggestion((string) $p['place_id'], $main, $secondary);
        }

        return array_slice($out, 0, 8);
    }

    public function place(string $placeId): ?GeoAddress
    {
        $body = $this->get('/places/v1/details', ['place_id' => $placeId]);
        $result = $body['result'] ?? ($body['results'][0] ?? null);
        if (! is_array($result)) {
            return null;
        }
        $loc = $result['geometry']['location'] ?? null;
        if (! isset($loc['lat'], $loc['lng'])) {
            return null;
        }

        return $this->address($result, (float) $loc['lat'], (float) $loc['lng']);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function get(string $path, array $params): array
    {
        if (! $this->key) {
            throw new GeoUnavailable('Ola Maps key is not set (OLA_MAPS_API_KEY).');
        }

        try {
            $res = Http::baseUrl($this->baseUrl)
                ->timeout($this->timeout)
                ->acceptJson()
                ->withHeaders(['X-Request-Id' => (string) Str::uuid()])
                ->get($path, [...$params, 'api_key' => $this->key]);
        } catch (ConnectionException $e) {
            throw new GeoUnavailable('Ola Maps did not answer.', 0, $e);
        }

        if (! $res->successful()) {
            // The key is part of the URL: log the status only
            Log::warning('Ola Maps request failed', ['path' => $path, 'status' => $res->status()]);
            throw new GeoUnavailable('Ola Maps answered '.$res->status().'.');
        }

        return (array) $res->json();
    }

    /** @param array<string, mixed> $r */
    private function address(array $r, float $lat, float $lng): GeoAddress
    {
        $part = function (string ...$types) use ($r): string {
            foreach ($types as $type) {
                foreach ((array) ($r['address_components'] ?? []) as $c) {
                    if (in_array($type, (array) ($c['types'] ?? []), true) && trim((string) ($c['long_name'] ?? '')) !== '') {
                        return trim((string) $c['long_name']);
                    }
                }
            }

            return '';
        };

        $formatted = trim((string) ($r['formatted_address'] ?? ''));
        $city = $part('locality', 'administrative_area_level_3', 'administrative_area_level_2');
        $title = $part('sublocality_level_1', 'sublocality', 'neighborhood', 'sublocality_level_2')
            ?: trim((string) ($r['name'] ?? ''))
            ?: $this->split($formatted)[0]
            ?: $city
            ?: 'Pinned location';
        $postal = $part('postal_code');
        if ($postal === '' && preg_match('/\b(\d{6})\b/', $formatted, $m)) {
            $postal = $m[1];
        }

        return new GeoAddress($title, $formatted, $city, $part('administrative_area_level_1'), $postal, $lat, $lng);
    }

    /**
     * "Sector 18, Noida, Uttar Pradesh" → ["Sector 18", "Noida, Uttar Pradesh"]
     *
     * @return array{0: string, 1: string}
     */
    private function split(string $text): array
    {
        $parts = array_map('trim', explode(',', $text, 2));

        return [$parts[0], $parts[1] ?? ''];
    }
}

<?php

namespace App\Geo;

use App\Geo\Contracts\GeoProviderInterface;
use App\Geo\DTOs\GeoAddress;
use App\Geo\DTOs\GeoSuggestion;
use Illuminate\Support\Facades\Cache;

/**
 * Address lookups for the apps, cached so repeated pins and searches don't cost paid provider calls.
 */
class GeoService
{
    public function __construct(private readonly GeoProviderInterface $provider) {}

    public function reverse(float $lat, float $lng): ?GeoAddress
    {
        // ~11 m grid: a pin nudged by a few metres reuses the answer
        $key = sprintf('geo:rev:%s:%.4f,%.4f', config('maps.driver'), $lat, $lng);
        $data = Cache::get($key);
        if (! is_array($data)) {
            $found = $this->provider->reverse($lat, $lng);
            if (! $found) {
                return null;
            }
            $data = $found->toArray(true);
            Cache::put($key, $data, now()->addDays((int) config('maps.cache.reverse_days')));
        }

        return GeoAddress::fromArray($data);
    }

    /** @return list<GeoSuggestion> */
    public function autocomplete(string $query, ?float $lat, ?float $lng): array
    {
        $query = trim(preg_replace('/\s+/', ' ', $query) ?? '');
        // ~1 km grid for the bias point: nearby customers typing the same words share an answer
        $near = $lat !== null && $lng !== null ? sprintf('%.2f,%.2f', $lat, $lng) : '-';
        $key = 'geo:ac:'.config('maps.driver').':'.$near.':'.sha1(mb_strtolower($query));

        /** @var list<array{placeId: string, title: string, subtitle: string}> $rows */
        $rows = Cache::remember($key, now()->addHours((int) config('maps.cache.autocomplete_hours')), fn () => array_map(
            fn (GeoSuggestion $s) => $s->toArray(),
            $this->provider->autocomplete($query, $lat, $lng),
        ));

        return array_map(fn (array $r) => new GeoSuggestion($r['placeId'], $r['title'], $r['subtitle']), $rows);
    }

    public function place(string $placeId): ?GeoAddress
    {
        $key = 'geo:place:'.config('maps.driver').':'.sha1($placeId);
        $data = Cache::get($key);
        if (! is_array($data)) {
            $found = $this->provider->place($placeId);
            if (! $found) {
                return null;
            }
            $data = $found->toArray(true);
            Cache::put($key, $data, now()->addDays((int) config('maps.cache.place_days')));
        }

        return GeoAddress::fromArray($data);
    }
}

<?php

namespace App\Stores\Services;

use App\Billing\Services\BillingAccess;
use App\Enums\SellerStatus;
use App\Models\Store;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class StoreAvailability
{
    /** @return Builder<Store> */
    private function publicStores(): Builder
    {
        return Store::withoutGlobalScope(MerchantScope::class)->whereNull('archived_at')
            // Approved merchants whose plan is paid (or in trial or grace): a lapsed plan takes the stores off the app
            ->whereHas('merchant', fn ($merchant) => BillingAccess::onlyServing($merchant->where('status', SellerStatus::Approved)))->with('merchant');
    }

    public function selected(Request $request): Store
    {
        $id = (string) $request->header('X-Store-Id');
        $store = Str::isUlid($id) ? $this->publicStores()->find($id) : null;
        if ($store === null) {
            throw new HttpResponseException(response()->json(['error' => [
                'code' => 'validation_failed', 'message' => 'Select a delivery store.',
                'fields' => ['X-Store-Id' => ['Select a valid delivery store.']],
            ]], 422));
        }

        return $store;
    }

    /** @return array<string, mixed> */
    public function forPoint(float $lat, float $lng): array
    {
        $covering = $this->covering($lat, $lng);
        $match = $covering['open'][0] ?? $covering['closed'][0] ?? null;
        if ($match === null) {
            return ['serviceable' => false, 'store' => null, 'etaMinutes' => null, 'isOpen' => false, 'message' => 'Delivery is unavailable at this location.'];
        }

        [$store, $distance] = $match;
        $interval = OpeningHours::currentOrNext($store->opening_hours, now());
        $open = $covering['open'] !== [];

        return [
            'serviceable' => true,
            'store' => $this->summary($store, $interval),
            'etaMinutes' => $open ? $this->eta($store, $distance) : null,
            'isOpen' => $open,
            'message' => $open ? null : ($store->is_open && $interval !== null
                ? 'Reopens '.$interval['start']->format('D, g:i A').' IST.'
                : 'This store is temporarily closed.'),
        ];
    }

    /**
     * Open stores whose radius covers the point, nearest first, for switching between them.
     *
     * @return list<array<string, mixed>>
     */
    public function nearby(float $lat, float $lng): array
    {
        $now = now();

        return array_map(fn (array $match): array => $this->summary($match[0], OpeningHours::currentOrNext($match[0]->opening_hours, $now))
            + ['etaMinutes' => $this->eta($match[0], $match[1])], $this->covering($lat, $lng)['open']);
    }

    /**
     * Approved, unarchived stores covering the point (inclusive radius), split by effectively open, nearest first,
     * equal distances by store ID.
     *
     * @return array{open: list<array{Store, float}>, closed: list<array{Store, float}>}
     */
    private function covering(float $lat, float $lng): array
    {
        $now = now();
        $found = ['open' => [], 'closed' => []];
        foreach ($this->publicStores()->orderBy('id')->cursor() as $store) {
            $distance = $this->distance($store, $lat, $lng);
            if ($distance <= (int) $store->delivery_radius_m) {
                $found[$store->is_open && OpeningHours::contains($store->opening_hours, $now) ? 'open' : 'closed'][] = [$store, $distance];
            }
        }

        // Stable sort keeps the store ID order for equal distances
        foreach ($found as &$list) {
            usort($list, fn (array $a, array $b): int => $a[1] <=> $b[1]);
        }

        return $found;
    }

    /**
     * @param  array{opens_at: string, closes_at: string}|null  $interval
     * @return array<string, mixed>
     */
    private function summary(Store $store, ?array $interval): array
    {
        return [
            'id' => $store->id, 'name' => $store->name,
            'location' => ['lat' => (float) $store->lat, 'lng' => (float) $store->lng],
            'opensAt' => $interval['opens_at'] ?? '', 'closesAt' => $interval['closes_at'] ?? '',
        ];
    }

    public function covers(Store $store, ?float $lat, ?float $lng): bool
    {
        return $lat !== null && $lng !== null && $this->distance($store, $lat, $lng) <= (int) $store->delivery_radius_m;
    }

    public function eta(Store $store, float $distance): int
    {
        $kmPerHour = max(1, (float) config('sprynt_api.delivery_speed_kmh', 20));

        return (int) $store->avg_prep_minutes + max(1, (int) ceil($distance * 60 / (1000 * $kmPerHour)));
    }

    public function distance(Store $store, float $lat, float $lng): float
    {
        $from = deg2rad((float) $store->lat);
        $to = deg2rad($lat);
        $longitudeDelta = deg2rad($lng - (float) $store->lng);
        $halfChord = sin(($to - $from) / 2) ** 2 + cos($from) * cos($to) * sin($longitudeDelta / 2) ** 2;

        return 12742000 * asin(sqrt(max(0, min(1, $halfChord))));
    }
}

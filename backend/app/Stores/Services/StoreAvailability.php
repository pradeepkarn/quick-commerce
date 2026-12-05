<?php

namespace App\Stores\Services;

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
            ->whereHas('merchant', fn ($merchant) => $merchant->where('status', SellerStatus::Approved))->with('merchant');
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
        $now = now();
        $closestOpen = null;
        $closestClosed = null;
        foreach ($this->publicStores()->orderBy('id')->cursor() as $store) {
            $distance = $this->distance($store, $lat, $lng);
            if ($distance > (int) $store->delivery_radius_m) {
                continue;
            }

            if ($store->is_open && OpeningHours::contains($store->opening_hours, $now)) {
                if ($closestOpen === null || $distance < $closestOpen[1]) {
                    $closestOpen = [$store, $distance];
                }
            } elseif ($closestClosed === null || $distance < $closestClosed[1]) {
                $closestClosed = [$store, $distance];
            }
        }

        $match = $closestOpen ?? $closestClosed;
        if ($match === null) {
            return ['serviceable' => false, 'store' => null, 'etaMinutes' => null, 'isOpen' => false, 'message' => 'Delivery is unavailable at this location.'];
        }

        [$store, $distance] = $match;
        $interval = OpeningHours::currentOrNext($store->opening_hours, $now);
        $open = $closestOpen !== null;

        return [
            'serviceable' => true,
            'store' => [
                'id' => $store->id, 'name' => $store->name,
                'location' => ['lat' => (float) $store->lat, 'lng' => (float) $store->lng],
                'opensAt' => $interval['opens_at'] ?? '', 'closesAt' => $interval['closes_at'] ?? '',
            ],
            'etaMinutes' => $open ? $this->eta($store, $distance) : null,
            'isOpen' => $open,
            'message' => $open ? null : ($store->is_open && $interval !== null
                ? 'Reopens '.$interval['start']->format('D, g:i A').' IST.'
                : 'This store is temporarily closed.'),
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

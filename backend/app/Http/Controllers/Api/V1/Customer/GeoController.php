<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Geo\DTOs\GeoSuggestion;
use App\Geo\Exceptions\GeoUnavailable;
use App\Geo\GeoService;
use App\Http\Requests\Api\V1\GeoAutocompleteRequest;
use App\Http\Requests\Api\V1\ServiceabilityRequest;
use Illuminate\Http\JsonResponse;

/** Map lookups for the address screens: pin → address, typed search, and a picked suggestion. */
class GeoController
{
    public function __construct(private readonly GeoService $geo) {}

    public function reverse(ServiceabilityRequest $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $found = $this->geo->reverse((float) $request->validated('lat'), (float) $request->validated('lng'));

            return $found
                ? response()->json(['data' => $found->toArray()])
                : $this->error(404, 'not_found', 'We couldn’t find an address here. Please type it in.');
        });
    }

    public function autocomplete(GeoAutocompleteRequest $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $lat = $request->validated('lat');
            $lng = $request->validated('lng');
            $rows = $this->geo->autocomplete(
                (string) $request->validated('q'),
                $lat !== null ? (float) $lat : null,
                $lng !== null ? (float) $lng : null,
            );

            return response()->json(['data' => array_map(fn (GeoSuggestion $s) => $s->toArray(), $rows)]);
        });
    }

    public function place(string $placeId): JsonResponse
    {
        return $this->guard(function () use ($placeId) {
            $found = $this->geo->place($placeId);

            return $found && $found->lat !== null
                ? response()->json(['data' => $found->toArray(true)])
                : $this->error(404, 'not_found', 'Place not found.');
        });
    }

    /** @param callable(): JsonResponse $run */
    private function guard(callable $run): JsonResponse
    {
        try {
            return $run();
        } catch (GeoUnavailable) {
            // Provider failures are logged where they happen (without the key)
            return $this->error(503, 'maps_unavailable', 'Address search isn’t working right now. Please type your address.');
        }
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}

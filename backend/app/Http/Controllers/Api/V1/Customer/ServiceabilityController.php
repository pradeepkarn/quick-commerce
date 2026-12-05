<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Requests\Api\V1\ServiceabilityRequest;
use App\Stores\Services\StoreAvailability;
use Illuminate\Http\JsonResponse;

class ServiceabilityController
{
    public function __invoke(ServiceabilityRequest $request, StoreAvailability $availability): JsonResponse
    {
        return response()->json(['data' => $availability->forPoint((float) $request->validated('lat'), (float) $request->validated('lng'))]);
    }
}

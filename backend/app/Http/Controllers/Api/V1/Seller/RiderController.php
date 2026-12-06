<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Billing\Exceptions\PlanLimitReached;
use App\Delivery\Services\MerchantRiderService;
use App\Http\Requests\Api\V1\SellerAddRiderRequest;
use App\Models\Rider;
use App\Models\SellerProfile;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Owner only (route permission): the merchant's own riders, shared by its stores. */
class RiderController
{
    public function __construct(private readonly MerchantRiderService $riders) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->riders->riders($this->merchant($request))->map(fn (Rider $r) => $this->payload($r))->all()]);
    }

    public function store(SellerAddRiderRequest $request): JsonResponse
    {
        try {
            $rider = $this->riders->add($this->merchant($request), (string) $request->validated('phone'), (string) ($request->validated('vehicleType') ?? 'bike'));
        } catch (PlanLimitReached $e) {
            throw $e; // answered as plan_limit (bootstrap/app.php)
        } catch (ValidationException $e) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Please check the highlighted fields.', 'fields' => $e->errors()]], 422);
        }

        return response()->json(['data' => $this->payload($rider)], 201);
    }

    public function destroy(Request $request, string $riderId): JsonResponse
    {
        return ctype_digit($riderId) && $this->riders->deactivate($this->merchant($request), (int) $riderId)
            ? response()->json(null, 204)
            : response()->json(['error' => ['code' => 'not_found', 'message' => 'Rider not found.']], 404);
    }

    private function merchant(Request $request): SellerProfile
    {
        $merchant = MerchantContext::access($request)?->merchant;
        abort_unless($merchant !== null, 403);

        return $merchant;
    }

    /** @return array{id: string, name: string, phone: string, vehicleType: string, isActive: bool, isOnline: bool} */
    private function payload(Rider $rider): array
    {
        return [
            'id' => (string) $rider->id, 'name' => (string) $rider->name, 'phone' => (string) $rider->phone,
            'vehicleType' => (string) $rider->vehicle_type, 'isActive' => $rider->is_active, 'isOnline' => $rider->is_online,
        ];
    }
}

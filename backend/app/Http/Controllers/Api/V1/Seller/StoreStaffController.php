<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Billing\Exceptions\PlanLimitReached;
use App\Http\Requests\Api\V1\SellerGrantStaffRequest;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Services\StoreStaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/** Owner only (route permission). The merchant scope limits the store to the owner's own active stores. */
class StoreStaffController
{
    public function __construct(private readonly StoreStaffService $staff) {}

    public function index(string $storeId): JsonResponse
    {
        return response()->json(['data' => $this->staff->members($this->findStore($storeId))->map(fn (StoreStaff $m) => $this->payload($m))->all()]);
    }

    public function store(SellerGrantStaffRequest $request, string $storeId): JsonResponse
    {
        try {
            $member = $this->staff->grant($this->findStore($storeId), (string) $request->validated('phone'), StoreStaffRole::from((string) $request->validated('role')));
        } catch (PlanLimitReached $e) {
            throw $e; // answered as plan_limit (bootstrap/app.php)
        } catch (ValidationException $e) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Please check the highlighted fields.', 'fields' => $e->errors()]], 422);
        }

        return response()->json(['data' => $this->payload($member)], 201);
    }

    public function destroy(string $storeId, string $userId): JsonResponse
    {
        $removed = ctype_digit($userId) && $this->staff->revoke($this->findStore($storeId), (int) $userId);

        return $removed
            ? response()->json(null, 204)
            : response()->json(['error' => ['code' => 'not_found', 'message' => 'Staff member not found.']], 404);
    }

    private function findStore(string $storeId): Store
    {
        return Store::query()->whereNull('archived_at')->findOr($storeId, fn () => abort(response()->json(['error' => ['code' => 'not_found', 'message' => 'Store not found.']], 404)));
    }

    /** @return array{userId: string, name: string|null, phone: string, role: string} */
    private function payload(StoreStaff $member): array
    {
        return ['userId' => (string) $member->user_id, 'name' => $member->user?->name, 'phone' => (string) $member->user?->phone, 'role' => $member->role->value];
    }
}

<?php

namespace App\Delivery\Services;

use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A merchant's own riders, shared across its stores, deliver that merchant's own-rider orders. The owner adds them by
 * the mobile number of a verified account and can stop them; riders are deactivated, not deleted, to keep history.
 */
class MerchantRiderService
{
    /** @return Collection<int, Rider> */
    public function riders(SellerProfile $merchant): Collection
    {
        return Rider::query()->where('merchant_id', $merchant->id)->orderByDesc('is_active')->orderBy('name')->get();
    }

    public function add(SellerProfile $merchant, string $phone, string $vehicleType = 'bike'): Rider
    {
        $user = User::query()->where('phone', $phone)->where('is_active', true)->whereNotNull('phone_verified_at')->first();
        if ($user === null || $user->isAnonymized()) {
            throw ValidationException::withMessages(['phone' => 'No verified account uses this number. Ask them to sign in to the rider app once first.']);
        }

        $existing = Rider::query()->where('user_id', $user->id)->first();
        if ($existing !== null && $existing->merchant_id !== $merchant->id) {
            throw ValidationException::withMessages(['phone' => 'This person already rides for someone else.']);
        }

        $rider = $existing ?? new Rider(['user_id' => $user->id, 'merchant_id' => $merchant->id, 'pay_type' => 'salary']);
        $rider->fill([
            'name' => $user->name ?: 'Rider '.substr($phone, -4),
            'phone' => $phone,
            'vehicle_type' => $vehicleType,
            'is_active' => true,
        ])->save();

        return $rider;
    }

    /** False when it isn't one of the merchant's riders. They go offline and see no more jobs from the next request. */
    public function deactivate(SellerProfile $merchant, int $riderId): bool
    {
        return Rider::query()->where('merchant_id', $merchant->id)->whereKey($riderId)
            ->update(['is_active' => false, 'is_online' => false]) > 0;
    }
}

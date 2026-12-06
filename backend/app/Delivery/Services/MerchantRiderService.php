<?php

namespace App\Delivery\Services;

use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A merchant's own riders, shared across its stores, deliver that merchant's own-rider orders. The owner adds them by
 * mobile number and can stop them; riders are deactivated, not deleted, to keep history.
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
        // A new number gets an account; the rider verifies it with the OTP at first sign-in to the rider app
        $user = User::findOrInviteByPhone($phone);
        if ($user === null) {
            throw ValidationException::withMessages(['phone' => 'This number can’t be added. Ask them to contact support.']);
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

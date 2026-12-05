<?php

namespace App\Stores\Services;

use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The owner grants and revokes manager and picker memberships. Revocation takes effect on the next request. */
class StoreStaffService
{
    /** @return Collection<int, StoreStaff> */
    public function members(Store $store): Collection
    {
        return $store->staff()->with('user')->orderBy('role')->orderBy('id')->get();
    }

    /** Add someone by the mobile number of their verified account, or change their role. */
    public function grant(Store $store, string $phone, StoreStaffRole $role): StoreStaff
    {
        if ($role === StoreStaffRole::Owner) {
            throw ValidationException::withMessages(['role' => 'Choose manager or picker.']);
        }

        $user = User::query()->where('phone', $phone)->where('is_active', true)->whereNotNull('phone_verified_at')->first();
        if ($user === null || $user->isAnonymized()) {
            throw ValidationException::withMessages(['phone' => 'No verified account uses this number. Ask them to sign in to the app once first.']);
        }
        if ($user->id === $store->merchant()->withoutGlobalScopes()->value('user_id')) {
            throw ValidationException::withMessages(['phone' => 'This is the owner, who already has every store.']);
        }

        return DB::transaction(fn () => $store->staff()->updateOrCreate(['user_id' => $user->id], ['role' => $role])->load('user'));
    }

    /** False when there is no such manager or picker (the owner can't be removed here). */
    public function revoke(Store $store, int $userId): bool
    {
        return $store->staff()->where('user_id', $userId)->where('role', '!=', StoreStaffRole::Owner->value)->delete() > 0;
    }
}

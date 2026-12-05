<?php

namespace App\Stores\Tenancy;

use App\Models\User;
use Illuminate\Http\Request;

final class MerchantContext
{
    private const ATTRIBUTE = 'merchant_context_id';

    public static function set(Request $request, ?User $owner): void
    {
        $request->attributes->set(self::ATTRIBUTE, $owner?->sellerProfile?->id);
    }

    public static function clear(Request $request): void
    {
        $request->attributes->remove(self::ATTRIBUTE);
    }

    public static function isSellerRequest(Request $request): bool
    {
        return $request->attributes->has(self::ATTRIBUTE);
    }

    public static function id(Request $request): ?int
    {
        $id = $request->attributes->get(self::ATTRIBUTE);

        return is_int($id) ? $id : null;
    }
}

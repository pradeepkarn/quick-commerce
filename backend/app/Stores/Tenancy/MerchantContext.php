<?php

namespace App\Stores\Tenancy;

use App\Models\User;
use App\Stores\Access\SellerAccess;
use Illuminate\Http\Request;

final class MerchantContext
{
    private const ATTRIBUTE = 'merchant_context_id';

    private const ACCESS = 'merchant_context_access';

    /** Web panel: the signed-in owner's merchant. */
    public static function set(Request $request, ?User $owner): void
    {
        $request->attributes->set(self::ATTRIBUTE, $owner?->sellerProfile?->id);
    }

    /** Seller API: the merchant, store and role resolved from the account's current memberships. */
    public static function setAccess(Request $request, SellerAccess $access): void
    {
        $request->attributes->set(self::ATTRIBUTE, $access->merchant?->id);
        $request->attributes->set(self::ACCESS, $access);
    }

    public static function clear(Request $request): void
    {
        $request->attributes->remove(self::ATTRIBUTE);
        $request->attributes->remove(self::ACCESS);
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

    public static function access(Request $request): ?SellerAccess
    {
        $access = $request->attributes->get(self::ACCESS);

        return $access instanceof SellerAccess ? $access : null;
    }
}

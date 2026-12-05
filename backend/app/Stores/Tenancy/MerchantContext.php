<?php

namespace App\Stores\Tenancy;

use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Access\SellerAccess;
use App\Stores\Access\SellerAccessResolver;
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

    /** The merchant the current request works for (the owner's own, or the one whose store staff picked). */
    public static function merchant(): ?SellerProfile
    {
        $request = request();
        $access = self::access($request);
        // Outside a resolved request (a component mounted directly), work it out from the signed-in account
        if ($access === null) {
            $user = auth('web')->user();
            if ($user instanceof User) {
                $resolver = app(SellerAccessResolver::class);
                $access = $request->hasSession() ? $resolver->resolveForSession($user, $request->session()) : $resolver->resolve($user, null);
            }
        }

        return $access?->merchant;
    }

    public static function access(Request $request): ?SellerAccess
    {
        $access = $request->attributes->get(self::ACCESS);

        return $access instanceof SellerAccess ? $access : null;
    }
}

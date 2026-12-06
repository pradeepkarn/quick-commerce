<?php

namespace App\Billing\Enums;

enum PlanLimit: string
{
    case Stores = 'max_stores';
    case ListingsPerStore = 'max_listings_per_store';
    case Staff = 'max_staff';
    case Riders = 'max_riders';

    /** "1 store", "300 products in each store". */
    public function describe(int $limit): string
    {
        return match ($this) {
            self::Stores => $limit.' '.($limit === 1 ? 'store' : 'stores'),
            self::ListingsPerStore => $limit.' '.($limit === 1 ? 'product' : 'products').' in each store',
            self::Staff => $limit.' staff '.($limit === 1 ? 'member' : 'members'),
            self::Riders => $limit.' '.($limit === 1 ? 'rider' : 'riders'),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Stores => 'Stores',
            self::ListingsPerStore => 'Products per store',
            self::Staff => 'Staff',
            self::Riders => 'Riders',
        };
    }
}

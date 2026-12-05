<?php

namespace App\Stores\Enums;

enum StoreStaffRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Picker = 'picker';

    public function can(StorePermission $permission): bool
    {
        return match ($this) {
            self::Owner => true,
            self::Manager => in_array($permission, [
                StorePermission::ViewOrders, StorePermission::AcceptOrders, StorePermission::FulfilOrders,
                StorePermission::ManageCatalog, StorePermission::ToggleStore, StorePermission::ViewReports,
            ], true),
            self::Picker => in_array($permission, [StorePermission::ViewOrders, StorePermission::FulfilOrders], true),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Manager => 'Manager',
            self::Picker => 'Picker',
        };
    }
}

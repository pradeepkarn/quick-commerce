<?php

namespace App\Stores\Enums;

enum StoreStaffRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Picker = 'picker';
}

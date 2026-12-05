<?php

namespace App\Stores\Enums;

enum DeliveryMode: string
{
    case OwnRiders = 'own_rider';
    case PlatformPool = 'platform_pool';
    case Shadowfax = 'shadowfax';

    public function label(): string
    {
        return match ($this) {
            self::OwnRiders => 'Own riders',
            self::PlatformPool => 'Platform pool',
            self::Shadowfax => 'Shadowfax',
        };
    }
}

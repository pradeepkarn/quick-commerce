<?php

namespace App\Geo;

use App\Geo\Contracts\GeoProviderInterface;
use App\Geo\Providers\OlaMapsProvider;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class GeoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(GeoProviderInterface::class, function () {
            return match (config('maps.driver')) {
                'ola' => new OlaMapsProvider(
                    config('maps.ola.key') ?: null,
                    (string) config('maps.ola.base_url'),
                    (int) config('maps.timeout'),
                    (int) config('maps.bias_radius_m'),
                ),
                default => throw new InvalidArgumentException('Unknown MAPS_DRIVER: '.config('maps.driver')),
            };
        });
    }
}

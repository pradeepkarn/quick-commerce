<?php

namespace App\Fees;

use App\Fees\Contracts\FeeCalculatorInterface;
use App\Fees\Contracts\FeeScheduleServiceInterface;
use App\Fees\Services\FeeCalculator;
use App\Fees\Services\FeeScheduleService;
use Illuminate\Support\ServiceProvider;

/**
 * The marketplace fees in Admin → Fees: commission, closing and collection fees, and the taxes on a seller's sale.
 */
class FeesServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        FeeScheduleServiceInterface::class => FeeScheduleService::class,
        FeeCalculatorInterface::class => FeeCalculator::class,
    ];
}

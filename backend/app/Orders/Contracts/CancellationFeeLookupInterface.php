<?php

namespace App\Orders\Contracts;

use App\Orders\Models\SellerOrder;
use App\Payments\DTOs\CancellationFeeDto;
use Carbon\CarbonInterface;

/**
 * What a customer cancelling a paid package now would pay as the cancellation fee, and get back
 * (docs/prompts/cancellation-fee.md). Implemented by Payments, which knows the gateway's charge.
 */
interface CancellationFeeLookupInterface
{
    public function forSellerOrder(SellerOrder $sellerOrder, ?CarbonInterface $now = null): CancellationFeeDto;
}

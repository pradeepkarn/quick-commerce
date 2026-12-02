<?php

namespace App\Settlements\Contracts;

use App\Settlements\DTOs\SettlementSummaryDto;
use App\Settlements\Models\SellerOrderSettlement;

/**
 * Sellers' settlements after their hold: released for payout, looked up and summarised. App orders create them on
 * delivery (App\Settlements\Services\AppOrderSettlementService).
 */
interface SettlementServiceInterface
{
    /**
     * Move settlements whose hold has passed to Eligible (ready for the next weekly payout).
     */
    public function releaseMaturedSettlements(): int;

    public function getSettlementBySellerOrderId(string $sellerOrderId): ?SellerOrderSettlement;

    public function getSettlementSummary(SellerOrderSettlement $settlement): SettlementSummaryDto;
}

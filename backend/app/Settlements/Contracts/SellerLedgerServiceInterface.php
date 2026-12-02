<?php

namespace App\Settlements\Contracts;

use App\Fees\DTOs\FeeBreakdownDto;
use App\Settlements\DTOs\SellerBalanceDto;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use Illuminate\Database\Eloquent\Collection;

/**
 * Each seller's ledger: the sale and the fees and taxes against it, per settlement, and the seller's balance.
 */
interface SellerLedgerServiceInterface
{
    /**
     * Record the ledger entries of a new settlement: the sale, then each fee and tax (safe to call twice).
     *
     * @param  array<int, FeeBreakdownDto>  $feeSnapshots  one per order item, tagged with its order item id
     */
    public function recordEntriesForSettlement(SellerOrderSettlement $settlement, array $feeSnapshots): void;

    public function getSellerBalance(int $sellerId): SellerBalanceDto;

    /**
     * @return Collection<int, SellerLedgerEntry>
     */
    public function getLedgerEntriesForSettlement(string $settlementId): Collection;
}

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

    /**
     * A refund after delivery that the seller pays: reverse some units of one order item, as if never sold (the sale
     * comes off, its fees and taxes go back). The seller's next payout holds the net back. Safe to call twice.
     *
     * @param  string  $sellerOrderId  the settlement key ("app:{order}:{seller}")
     * @param  int  $unitsBefore  units of this item refunded earlier
     * @return int the change to what the seller is owed (negative)
     *
     * @throws \DomainException when the item has no settlement entries yet
     */
    public function reverseItemForRefund(string $sellerOrderId, int $orderItemId, int $unitsBefore, int $units, int $lineQty, string $refundId): int;

    public function getSellerBalance(int $sellerId): SellerBalanceDto;

    /**
     * @return Collection<int, SellerLedgerEntry>
     */
    public function getLedgerEntriesForSettlement(string $settlementId): Collection;
}

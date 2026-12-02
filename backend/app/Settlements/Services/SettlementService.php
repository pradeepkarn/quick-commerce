<?php

namespace App\Settlements\Services;

use App\Settlements\Contracts\SettlementServiceInterface;
use App\Settlements\DTOs\SettlementSummaryDto;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Events\SettlementEligible;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use Carbon\CarbonImmutable;

class SettlementService implements SettlementServiceInterface
{
    public function releaseMaturedSettlements(): int
    {
        // hold_until is stored in app time (UTC); an IST-zoned "now" would be bound as IST wall-clock
        // and release settlements 5.5 hours early
        $now = CarbonImmutable::now();

        $matured = SellerOrderSettlement::where('status', SettlementStatus::OnHold)
            ->where('is_partial_delivery_hold', false)
            ->where('is_return_hold', false)
            ->where('hold_until', '<=', $now)
            ->get();

        $count = 0;
        foreach ($matured as $settlement) {
            $settlement->update(['status' => SettlementStatus::Eligible]);
            SettlementEligible::dispatch(
                $settlement->id,
                $settlement->seller_order_id,
                $settlement->seller_profile_id
            );
            $count++;
        }

        return $count;
    }

    public function getSettlementBySellerOrderId(string $sellerOrderId): ?SellerOrderSettlement
    {
        return SellerOrderSettlement::forSellerOrder($sellerOrderId)->first();
    }

    public function getSettlementSummary(SellerOrderSettlement $settlement): SettlementSummaryDto
    {
        $entries = SellerLedgerEntry::where('seller_order_id', $settlement->seller_order_id)
            ->where('type', '!=', LedgerEntryType::Reversal->value)
            ->get();

        $commissionPaise = abs((int) $entries->where('type', LedgerEntryType::Commission)->sum('amount'));
        $closingFeePaise = abs((int) $entries->where('type', LedgerEntryType::ClosingFee)->sum('amount'));
        $shippingFeePaise = abs((int) $entries->where('type', LedgerEntryType::ShippingFee)->sum('amount'));
        $paymentFeePaise = abs((int) $entries->where('type', LedgerEntryType::CollectionFee)->sum('amount'));
        $gstOnFeesPaise = abs((int) $entries->where('type', LedgerEntryType::GstOnFees)->sum('amount'));
        $tdsPaise = abs((int) $entries->where('type', LedgerEntryType::Tds)->sum('amount'));
        $tcsPaise = abs((int) $entries->where('type', LedgerEntryType::Tcs)->sum('amount'));

        return new SettlementSummaryDto(
            settlementId: $settlement->id,
            sellerOrderId: $settlement->seller_order_id,
            sellerId: $settlement->seller_profile_id,
            status: $settlement->status,
            grossPaise: $settlement->gross_amount,
            commissionPaise: $commissionPaise,
            closingFeePaise: $closingFeePaise,
            shippingFeePaise: $shippingFeePaise,
            paymentFeePaise: $paymentFeePaise,
            gstOnFeesPaise: $gstOnFeesPaise,
            tdsPaise: $tdsPaise,
            tcsPaise: $tcsPaise,
            netPaise: $settlement->net_payout,
            returnWindowDays: $settlement->return_window_days,
            holdUntil: $settlement->hold_until ? CarbonImmutable::parse($settlement->hold_until) : null,
            releasedAt: $settlement->status === SettlementStatus::Eligible || $settlement->status === SettlementStatus::Paid ? ($settlement->hold_until ? CarbonImmutable::parse($settlement->hold_until) : null) : null,
            payoutId: $settlement->payout_id,
            createdAt: CarbonImmutable::parse($settlement->created_at),
        );
    }
}

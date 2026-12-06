<?php

namespace App\Settlements\Services;

use App\Settlements\Contracts\SellerMoneyOverviewInterface;
use App\Settlements\Contracts\SellerOrderReferenceLookupInterface;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerOrderSettlement;
use App\Settlements\Models\SellerPayout;

class SellerMoneyOverviewService implements SellerMoneyOverviewInterface
{
    public function __construct(private readonly SellerOrderReferenceLookupInterface $orders) {}

    public function recent(int $sellerId, int $limit = 20): array
    {
        $settlements = SellerOrderSettlement::query()
            ->where('seller_profile_id', $sellerId)
            ->where('status', '!=', SettlementStatus::Void->value)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
        $refs = $this->orders->forSellerOrders($settlements->pluck('seller_order_id')->unique()->values()->all());

        $payouts = SellerPayout::query()
            ->where('seller_profile_id', $sellerId)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        return [
            'settlements' => array_values($settlements->map(fn (SellerOrderSettlement $s) => [
                'id' => (string) $s->id,
                'orderNumber' => ($refs[$s->seller_order_id] ?? null)?->orderNumber,
                'gross' => (int) $s->gross_amount,
                'deductions' => (int) $s->total_deductions,
                'net' => (int) $s->net_payout,
                'status' => $s->status->value,
                'holdUntil' => $s->hold_until?->toIso8601String(),
                'paidAt' => $s->paid_at?->toIso8601String(),
                'createdAt' => $s->created_at->toIso8601String(),
            ])->all()),
            'payouts' => array_values($payouts->map(fn (SellerPayout $p) => [
                'id' => (string) $p->id,
                'net' => (int) $p->net_amount,
                'status' => $p->status->value,
                'bankAccount' => (string) $p->bank_account_number_masked,
                'utr' => $p->utr ?: null,
                'paidAt' => $p->paid_at?->toIso8601String(),
                'createdAt' => $p->created_at->toIso8601String(),
            ])->all()),
        ];
    }
}

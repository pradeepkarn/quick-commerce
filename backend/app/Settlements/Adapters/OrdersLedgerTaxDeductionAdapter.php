<?php

namespace App\Settlements\Adapters;

use App\Orders\Contracts\LedgerTaxDeductionLookupInterface;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Models\SellerLedgerEntry;
use Carbon\CarbonImmutable;

class OrdersLedgerTaxDeductionAdapter implements LedgerTaxDeductionLookupInterface
{
    public function monthly(?int $sellerProfileId, CarbonImmutable $startUtc, CarbonImmutable $endUtc): array
    {
        $timezone = (string) config('app.display_timezone', 'Asia/Kolkata');
        $months = [];

        $entries = SellerLedgerEntry::query()
            ->when($sellerProfileId !== null, fn ($q) => $q->where('seller_profile_id', $sellerProfileId))
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->where(fn ($q) => $q
                ->whereIn('type', [LedgerEntryType::Tcs->value, LedgerEntryType::Tds->value])
                // A reversal's key is "reversal:" + the original key, which names the original type
                ->orWhere(fn ($q) => $q->where('type', LedgerEntryType::Reversal->value)
                    ->where(fn ($q) => $q->where('source_key', 'like', '%:tcs:%')->orWhere('source_key', 'like', '%:tds:%'))))
            ->select(['id', 'type', 'amount', 'source_key', 'created_at'])
            ->lazyById(1000);

        foreach ($entries as $entry) {
            /** @var SellerLedgerEntry $entry */
            $tax = match (true) {
                $entry->type === LedgerEntryType::Tcs, str_contains($entry->source_key, ':tcs:') => 'tcs',
                default => 'tds',
            };
            $month = $entry->created_at->copy()->setTimezone($timezone)->format('Y-m');
            $months[$month] ??= ['tcs' => 0, 'tds' => 0];
            // Deductions are debits (negative); their reversals are credits
            $months[$month][$tax] -= $entry->amount;
        }

        ksort($months);

        return $months;
    }
}

<?php

namespace App\Orders\Contracts;

use Carbon\CarbonImmutable;

/**
 * GST TCS and income-tax TDS actually deducted in the seller's ledger, for Orders' TCS report. Implemented by
 * Settlements.
 */
interface LedgerTaxDeductionLookupInterface
{
    /**
     * Net of reversals, per month of the ledger entry (display timezone), as positive paise.
     *
     * @param  int|null  $sellerProfileId  null for every seller
     * @return array<string, array{tcs: int, tds: int}> keyed by "YYYY-MM"
     */
    public function monthly(?int $sellerProfileId, CarbonImmutable $startUtc, CarbonImmutable $endUtc): array;
}

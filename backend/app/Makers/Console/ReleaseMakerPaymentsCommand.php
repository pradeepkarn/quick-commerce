<?php

namespace App\Makers\Console;

use App\Makers\MakerAlerts;
use App\Makers\MakerPurchaseService;
use App\Makers\Models\MakerLedgerEntry;
use Illuminate\Console\Command;

/**
 * Daily (docs/prompts/artisan-makers.md, A3): held maker payments become due once the customer's return window has
 * closed, or at the 44-day limit. Tells the owner what became due.
 */
class ReleaseMakerPaymentsCommand extends Command
{
    protected $signature = 'makers:release-payments';

    protected $description = 'Move held maker payments to due when the return window closes or the 44-day limit is reached';

    public function handle(MakerPurchaseService $purchases, MakerAlerts $alerts): int
    {
        $since = now();
        $count = $purchases->releaseDue();
        if ($count > 0) {
            $total = (int) MakerLedgerEntry::where('type', MakerLedgerEntry::PURCHASE)->where('status', MakerLedgerEntry::DUE)
                ->where('due_at', '>=', $since)->sum('amount_paise');
            $alerts->paymentsDue($count, $total);
        }
        $this->info("{$count} maker payment(s) now due.");

        return self::SUCCESS;
    }
}

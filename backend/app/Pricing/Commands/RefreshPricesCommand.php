<?php

namespace App\Pricing\Commands;

use App\Models\Listing;
use App\Pricing\ListingPricer;
use Illuminate\Console\Command;

/**
 * Settlement pricing (docs/prompts/settlement-pricing.md): keeps each customer price giving the seller what they chose,
 * after fees or courier prices changed. Does nothing until PRICING_SETTLEMENT_LIVE is on.
 */
class RefreshPricesCommand extends Command
{
    protected $signature = 'pricing:refresh-prices {--dry-run : Only report}';

    protected $description = 'Update customer prices from what each seller gets (settlement pricing)';

    public function handle(ListingPricer $pricer): int
    {
        if (! config('pricing.live')) {
            $this->line('Settlement pricing is not live; nothing to do.');

            return self::SUCCESS;
        }

        $apply = ! $this->option('dry-run');
        $counts = [];
        Listing::with(['variant.product.vertical', 'sellerProfile'])->whereNotNull('settlement_paise')->orderBy('id')->chunkById(200, function ($listings) use ($pricer, $apply, &$counts) {
            foreach ($listings as $listing) {
                $result = $pricer->refresh($listing, $apply);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            }
        });

        foreach ($counts as $result => $count) {
            $this->line("{$result}: {$count}");
        }

        return self::SUCCESS;
    }
}

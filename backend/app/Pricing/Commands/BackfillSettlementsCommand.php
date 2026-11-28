<?php

namespace App\Pricing\Commands;

use App\Models\Listing;
use App\Pricing\ListingPricer;
use Illuminate\Console\Command;

/**
 * Settlement pricing F2 (docs/prompts/settlement-pricing.md): works out what each seller gets at today's customer price
 * and remembers it, so nobody's price moves when settlement pricing goes live. Prices are never changed here.
 */
class BackfillSettlementsCommand extends Command
{
    protected $signature = 'pricing:backfill-settlements {--apply : Save; without it only reports}';

    protected $description = 'Remember what each seller gets at today\'s price (settlement pricing)';

    public function handle(ListingPricer $pricer): int
    {
        $apply = (bool) $this->option('apply');
        $done = $noBox = $already = 0;

        Listing::with(['variant.product.vertical', 'sellerProfile'])->orderBy('id')->chunkById(200, function ($listings) use ($pricer, $apply, &$done, &$noBox, &$already) {
            foreach ($listings as $listing) {
                if ($listing->settlement_paise !== null) {
                    $already++;

                    continue;
                }
                $quote = $pricer->quote($listing);
                if ($quote === null) {
                    $noBox++;

                    continue;
                }
                if ($apply) {
                    $listing->forceFill(['settlement_paise' => $quote->settlementPaise, 'price_shipping_paise' => $quote->shippingPaise])->save();
                }
                $done++;
            }
        });

        $this->info(($apply ? 'Saved' : 'Would save')." \"you get\" for {$done} listing(s); {$already} already had it; {$noBox} need a packed box size first.");
        if (! $apply) {
            $this->line('Nothing was changed. Run again with --apply to save.');
        }

        return self::SUCCESS;
    }
}

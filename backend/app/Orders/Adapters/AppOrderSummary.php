<?php

namespace App\Orders\Adapters;

use App\Models\CustomerOrderItem;
use Illuminate\Support\Collection;

/**
 * "Aashirvaad Atta 5 kg +2 more": a one-line summary of an app order's items, for support tickets.
 */
final class AppOrderSummary
{
    /**
     * @param  Collection<int, CustomerOrderItem>  $items
     */
    public static function of(Collection $items): string
    {
        $names = $items->map(fn (CustomerOrderItem $item) => (string) ($item->product_snapshot['name'] ?? 'Item'))->values();
        $summary = (string) $names->first();

        return $names->count() > 1 ? $summary.' +'.($names->count() - 1).' more' : $summary;
    }
}

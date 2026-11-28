<?php

namespace App\Returns\Exports\Concerns;

use App\Exports\DTOs\ExportScope;
use App\Returns\Contracts\ReturnsOrderExportLookupInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Return requests and undelivered items carry only a seller order id, so the seller limit goes through the seller's
 * seller orders.
 */
trait ScopesBySellerOrder
{
    abstract protected function orders(): ReturnsOrderExportLookupInterface;

    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    protected function limitToSeller(Builder $query, ExportScope $scope): Builder
    {
        if ($scope->sellerProfileId !== null) {
            $query->whereIn('seller_order_id', $this->orders()->sellerOrderIdsQuery($scope->sellerProfileId));
        }

        return $query;
    }

    /**
     * "lost_refund" → "Lost refund".
     */
    protected function words(?string $value): ?string
    {
        return $value === null || $value === '' ? null : Str::ucfirst(str_replace('_', ' ', $value));
    }
}

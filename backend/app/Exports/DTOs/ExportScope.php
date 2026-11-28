<?php

namespace App\Exports\DTOs;

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;

/**
 * Whose data a report may read. Every report query starts from apply(), so no report can leave out the seller limit.
 */
final readonly class ExportScope
{
    private function __construct(
        public ?int $sellerProfileId,
    ) {}

    public static function forSeller(int $sellerProfileId): self
    {
        return new self($sellerProfileId);
    }

    /**
     * Every seller: admin exports only (phase E4).
     */
    public static function allSellers(): self
    {
        return new self(null);
    }

    /**
     * @template TBuilder of BuilderContract
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function apply(BuilderContract $query, string $column = 'seller_profile_id'): BuilderContract
    {
        if ($this->sellerProfileId !== null) {
            $query->where($column, $this->sellerProfileId);
        }

        return $query;
    }
}

<?php

namespace App\Search\DTOs;

final readonly class SearchQuery
{
    /** @param list<int>|null $eligibleIds */
    public function __construct(
        public string $text,
        public int $limit,
        public ?array $eligibleIds = null,
    ) {}
}

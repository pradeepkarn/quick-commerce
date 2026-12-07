<?php

namespace App\Catalog\PhotoRead;

/** What a reader got back: the raw fields as the AI gave them (PackFields cleans them) and the tokens it used. */
final class PackReading
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly array $raw,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
    ) {}
}

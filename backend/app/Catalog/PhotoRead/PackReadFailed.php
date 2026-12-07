<?php

namespace App\Catalog\PhotoRead;

use RuntimeException;

/** The reader gave no usable answer. The message is safe to show the seller; tokens already spent are kept. */
class PackReadFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $detail = '',
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {
        parent::__construct($message);
    }
}

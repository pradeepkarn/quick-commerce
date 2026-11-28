<?php

namespace App\Ai\Data;

/**
 * A photo ready to send to an AI provider: shrunk, as JPEG, base64-encoded.
 */
final readonly class AiImage
{
    public function __construct(
        public string $base64,
        public string $mimeType = 'image/jpeg',
    ) {}
}

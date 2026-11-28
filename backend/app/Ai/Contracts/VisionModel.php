<?php

namespace App\Ai\Contracts;

use App\Ai\Data\AiImage;
use App\Ai\Exceptions\AiRequestFailed;

/**
 * One AI provider that can look at photos and answer in JSON. The provider is chosen in config/ai.php.
 */
interface VisionModel
{
    /**
     * Ask about the photos and get back the JSON object the schema describes.
     *
     * @param  list<AiImage>  $images
     * @param  array<string, mixed>  $schema  JSON Schema of the answer (an object with required properties)
     * @return array<string, mixed>
     *
     * @throws AiRequestFailed
     */
    public function json(string $instructions, string $prompt, array $images, array $schema): array;

    /**
     * The provider and model, for the usage log, e.g. "claude:claude-opus-5-5".
     */
    public function name(): string;
}

<?php

namespace App\Ai\Drivers;

use App\Ai\Contracts\VisionModel;
use App\Ai\Exceptions\AiRequestFailed;

/**
 * Used when AI_PROVIDER is "none" or has no key: every request is refused and nothing leaves the server.
 */
class DisabledVisionModel implements VisionModel
{
    public function json(string $instructions, string $prompt, array $images, array $schema): array
    {
        throw new AiRequestFailed('AI help is not set up on this site.');
    }

    public function name(): string
    {
        return 'none';
    }
}

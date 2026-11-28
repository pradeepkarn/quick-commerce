<?php

namespace App\Ai\Drivers;

use App\Ai\Exceptions\AiRequestFailed;

/**
 * Turns a provider's text answer into an array, tolerating a ```json fence around it.
 */
final class JsonAnswer
{
    /**
     * @return array<string, mixed>
     */
    public static function decode(?string $text, string $provider): array
    {
        $text = trim((string) $text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m)) {
            $text = $m[1];
        }

        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new AiRequestFailed("{$provider} did not answer in the expected format.");
        }

        return $data;
    }
}

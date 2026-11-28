<?php

namespace App\Ai\Drivers;

use App\Ai\Contracts\VisionModel;
use App\Ai\Exceptions\AiRequestFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Google's Gemini API (generateContent) with inline photos and a JSON answer.
 */
class GeminiVisionModel implements VisionModel
{
    public function __construct(
        protected string $apiKey,
        protected string $model,
        protected int $timeout,
    ) {}

    public function json(string $instructions, string $prompt, array $images, array $schema): array
    {
        $parts = [];
        foreach ($images as $image) {
            $parts[] = ['inline_data' => ['mime_type' => $image->mimeType, 'data' => $image->base64]];
        }
        // Gemini's response schema is a subset of JSON Schema, so the schema rides in the prompt instead
        $parts[] = ['text' => $prompt."\n\nAnswer with one JSON object matching this JSON Schema:\n".json_encode($schema, JSON_UNESCAPED_SLASHES)];

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $this->apiKey])->timeout($this->timeout)->acceptJson()
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($this->model).':generateContent', [
                    'systemInstruction' => ['parts' => [['text' => $instructions]]],
                    'contents' => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig' => ['responseMimeType' => 'application/json'],
                ]);
        } catch (ConnectionException $e) {
            throw new AiRequestFailed('Gemini did not answer in time.', previous: $e);
        }

        if ($response->failed()) {
            throw new AiRequestFailed('Gemini returned HTTP '.$response->status().': '.mb_substr((string) $response->json('error.message', $response->body()), 0, 300));
        }

        $finish = $response->json('candidates.0.finishReason');
        if (in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST'], true) || $response->json('promptFeedback.blockReason')) {
            throw new AiRequestFailed('Gemini declined to describe these photos.');
        }

        $text = '';
        foreach ((array) $response->json('candidates.0.content.parts', []) as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return JsonAnswer::decode($text, 'Gemini');
    }

    public function name(): string
    {
        return 'gemini:'.$this->model;
    }
}

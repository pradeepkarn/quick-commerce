<?php

namespace App\Ai\Drivers;

use App\Ai\Contracts\VisionModel;
use App\Ai\Exceptions\AiRequestFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Anthropic's Messages API (api.anthropic.com/v1/messages) with base64 photos and a JSON Schema answer.
 */
class ClaudeVisionModel implements VisionModel
{
    public function __construct(
        protected string $apiKey,
        protected string $model,
        protected int $timeout,
    ) {}

    public function json(string $instructions, string $prompt, array $images, array $schema): array
    {
        $content = [];
        foreach ($images as $image) {
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image->mimeType, 'data' => $image->base64]];
        }
        $content[] = ['type' => 'text', 'text' => $prompt];

        $body = [
            'model' => $this->model,
            'max_tokens' => 4000,
            'system' => $instructions,
            'messages' => [['role' => 'user', 'content' => $content]],
            // Describing a photo is light work
            'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        ];

        $headers = ['x-api-key' => $this->apiKey, 'anthropic-version' => '2026-10-21'];

        // Models that support it retry a safety decline on another model inside the same call
        if ($this->supportsServerFallback()) {
            $body['fallbacks'] = 'default';
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
        }

        try {
            $response = Http::withHeaders($headers)->timeout($this->timeout)->acceptJson()
                ->post('https://api.anthropic.com/v1/messages', $body);
        } catch (ConnectionException $e) {
            throw new AiRequestFailed('Claude did not answer in time.', previous: $e);
        }

        if ($response->failed()) {
            throw new AiRequestFailed('Claude returned HTTP '.$response->status().': '.mb_substr((string) $response->json('error.message', $response->body()), 0, 300));
        }

        if ($response->json('stop_reason') === 'refusal') {
            throw new AiRequestFailed('Claude declined to describe these photos.');
        }

        $text = '';
        foreach ((array) $response->json('content', []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return JsonAnswer::decode($text, 'Claude');
    }

    public function name(): string
    {
        return 'claude:'.$this->model;
    }

    protected function supportsServerFallback(): bool
    {
        return in_array($this->model, ['claude-opus-5-5', 'claude-opus-5', 'claude-fable-5-1', 'claude-sonnet-5-5'], true);
    }
}

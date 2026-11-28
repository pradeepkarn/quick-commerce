<?php

namespace App\Ai\Drivers;

use App\Ai\Contracts\VisionModel;
use App\Ai\Exceptions\AiRequestFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI's Chat Completions API with photos as data URLs and a JSON Schema answer.
 */
class OpenAiVisionModel implements VisionModel
{
    public function __construct(
        protected string $apiKey,
        protected string $model,
        protected int $timeout,
    ) {}

    public function json(string $instructions, string $prompt, array $images, array $schema): array
    {
        $content = [['type' => 'text', 'text' => $prompt]];
        foreach ($images as $image) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => "data:{$image->mimeType};base64,{$image->base64}", 'detail' => 'low']];
        }

        try {
            $response = Http::withToken($this->apiKey)->timeout($this->timeout)->acceptJson()
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $instructions],
                        ['role' => 'user', 'content' => $content],
                    ],
                    'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $schema]],
                ]);
        } catch (ConnectionException $e) {
            throw new AiRequestFailed('OpenAI did not answer in time.', previous: $e);
        }

        if ($response->failed()) {
            throw new AiRequestFailed('OpenAI returned HTTP '.$response->status().': '.mb_substr((string) $response->json('error.message', $response->body()), 0, 300));
        }

        if (filled($response->json('choices.0.message.refusal'))) {
            throw new AiRequestFailed('OpenAI declined to describe these photos.');
        }

        return JsonAnswer::decode($response->json('choices.0.message.content'), 'OpenAI');
    }

    public function name(): string
    {
        return 'openai:'.$this->model;
    }
}

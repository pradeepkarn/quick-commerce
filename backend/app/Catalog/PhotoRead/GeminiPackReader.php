<?php

namespace App\Catalog\PhotoRead;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Gemini (Google) over its REST generateContent API: the photos inline, JSON out against PackFields' schema, low
 * thinking to keep the cost down. Use the paid tier: on the free tier Google may use the photos.
 */
class GeminiPackReader implements PackReader
{
    public function provider(): string
    {
        return 'gemini';
    }

    public function model(): string
    {
        $model = config('photo_read.model');

        return is_string($model) && $model !== '' ? $model : (string) config('photo_read.providers.gemini.default_model');
    }

    public function read(array $photos, array $productTypes): PackReading
    {
        $key = (string) config('photo_read.providers.gemini.key');
        if ($key === '') {
            throw new PackReadFailed('Reading photos is not set up yet.', 'GEMINI_API_KEY is empty');
        }

        $parts = array_map(fn (array $p) => ['inlineData' => ['mimeType' => $p['mime'], 'data' => base64_encode($p['bytes'])]], $photos);
        $parts[] = ['text' => 'Read this product pack. Answer in JSON only.'];

        $body = [
            'systemInstruction' => ['parts' => [['text' => PackFields::prompt($productTypes)]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => PackFields::schema(),
                'thinkingConfig' => ['thinkingLevel' => 'LOW'],
            ],
        ];

        try {
            $response = Http::baseUrl((string) config('photo_read.providers.gemini.base_url'))
                ->timeout((int) config('photo_read.providers.gemini.timeout', 60))
                ->withHeaders(['x-goog-api-key' => $key])
                ->acceptJson()
                ->post('models/'.rawurlencode($this->model()).':generateContent', $body);
        } catch (ConnectionException $e) {
            throw new PackReadFailed('The photo reader did not answer. Try again, or fill the form yourself.', 'connection: '.$e->getMessage());
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $usage = is_array($json['usageMetadata'] ?? null) ? $json['usageMetadata'] : [];
        $in = (int) ($usage['promptTokenCount'] ?? 0);
        // Thinking tokens are billed as output
        $out = (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0);

        if ($response->failed()) {
            $message = is_array($json['error'] ?? null) ? (string) ($json['error']['message'] ?? '') : '';

            throw new PackReadFailed(
                $response->status() === 429 ? 'The photo reader is busy. Try again in a minute.' : 'The photo reader did not answer. Try again, or fill the form yourself.',
                'HTTP '.$response->status().($message !== '' ? ': '.mb_substr($message, 0, 200) : ''),
                $in,
                $out,
            );
        }

        $blocked = $json['promptFeedback']['blockReason'] ?? null;
        $candidate = $json['candidates'][0] ?? null;
        if (is_string($blocked) || ! is_array($candidate)) {
            throw new PackReadFailed('These photos could not be read. Take clear photos of the pack only.', 'blocked: '.(is_string($blocked) ? $blocked : 'no candidate'), $in, $out);
        }

        $finish = (string) ($candidate['finishReason'] ?? '');
        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            if (is_array($part) && ! ($part['thought'] ?? false) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        $raw = json_decode($text, true);

        if ($finish !== 'STOP' || ! is_array($raw)) {
            throw new PackReadFailed('These photos could not be read. Try again, or fill the form yourself.', 'finish: '.$finish.($raw === null ? ', not JSON' : ''), $in, $out);
        }

        return new PackReading($raw, $in, $out);
    }
}

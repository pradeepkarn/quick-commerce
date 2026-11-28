<?php

namespace App\Ai;

use App\Ai\Contracts\VisionModel;
use App\Ai\Drivers\ClaudeVisionModel;
use App\Ai\Drivers\DisabledVisionModel;
use App\Ai\Drivers\GeminiVisionModel;
use App\Ai\Drivers\OpenAiVisionModel;
use App\Ai\Support\AiImagePreparer;
use Illuminate\Support\ServiceProvider;

/**
 * AI help for sellers (config/ai.php). The provider is picked by AI_PROVIDER; without a key nothing is sent.
 */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AiAccess::class);

        $this->app->bind(AiImagePreparer::class, fn () => new AiImagePreparer((int) config('ai.image_max_px', 1024)));

        $this->app->bind(VisionModel::class, function () {
            $provider = (string) config('ai.provider');
            $key = (string) config('ai.api_key');
            $model = (string) (config('ai.model') ?: config("ai.default_models.{$provider}", ''));
            $timeout = (int) config('ai.timeout', 45);

            if ($key === '' || $model === '') {
                return new DisabledVisionModel;
            }

            return match ($provider) {
                'claude' => new ClaudeVisionModel($key, $model, $timeout),
                'openai' => new OpenAiVisionModel($key, $model, $timeout),
                'gemini' => new GeminiVisionModel($key, $model, $timeout),
                default => new DisabledVisionModel,
            };
        });
    }
}

<?php

namespace App\Ai;

use App\Ai\Data\AiImage;
use App\Ai\Exceptions\AiRequestFailed;
use App\Ai\Models\AiRequest;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Support\AdminPermissions;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Who may use AI help and how much: AI must be set up in .env, switched on for the seller by an admin, and within
 * the seller's daily limit, the per-product limit and the site-wide daily cap. Every request is logged; only
 * succeeded ones count, so a provider outage never costs a seller a try.
 */
class AiAccess
{
    public const PROVIDERS = ['claude', 'openai', 'gemini'];

    /** How long a saved, never-delivered answer may still answer the same question */
    public const SAVED_ANSWER_DAYS = 30;

    /**
     * The request behind the answer just returned (new, or the saved one reused), for markDelivered().
     */
    public ?AiRequest $lastRequest = null;

    /**
     * Whether a provider and key are set in .env.
     */
    public function configured(): bool
    {
        return in_array(config('ai.provider'), self::PROVIDERS, true) && filled(config('ai.api_key'));
    }

    /**
     * Whether to show AI buttons to this seller at all.
     */
    public function availableTo(?SellerProfile $seller): bool
    {
        return $seller !== null && $seller->ai_enabled && $this->configured();
    }

    public function dailyLimit(SellerProfile $seller): int
    {
        return $seller->ai_daily_limit ?? (int) config('ai.daily_limit_default');
    }

    public function usedToday(SellerProfile $seller): int
    {
        return AiRequest::where('seller_profile_id', $seller->id)
            ->where('status', AiRequest::SUCCEEDED)
            ->where('created_at', '>=', $this->startOfToday())
            ->count();
    }

    public function remainingToday(SellerProfile $seller): int
    {
        return max(0, $this->dailyLimit($seller) - $this->usedToday($seller));
    }

    /**
     * Why this request may not run, or null when it may.
     */
    public function refusal(?SellerProfile $seller, string $feature, ?int $productId = null): ?string
    {
        if (! $this->availableTo($seller)) {
            return 'AI help is not switched on for your account.';
        }

        if ($this->remainingToday($seller) <= 0) {
            return 'You have used all your AI help for today. It resets at midnight; please fill this in yourself for now.';
        }

        $perProduct = (int) config('ai.per_product_limit');
        if ($feature === AiRequest::FEATURE_PRODUCT_COPY && $productId !== null && $perProduct > 0) {
            $usedOnProduct = AiRequest::where('product_id', $productId)
                ->where('feature', $feature)
                ->where('status', AiRequest::SUCCEEDED)
                ->count();
            if ($usedOnProduct >= $perProduct) {
                return "AI has already written this product {$perProduct} times. Please edit the text yourself.";
            }
        }

        if ($this->siteUsedToday() >= (int) config('ai.daily_limit_total')) {
            return 'AI is busy today. Please fill this in yourself.';
        }

        return null;
    }

    /**
     * Run one AI request for a seller after the checks, logging how it went.
     *
     * @param  callable(): array<mixed>  $request
     * @return array<mixed>
     *
     * @throws AiRequestFailed when refused or when the provider fails
     */
    public function run(SellerProfile $seller, string $feature, ?int $productId, string $model, callable $request, ?string $inputKey = null): array
    {
        $owner = ['seller_profile_id' => $seller->id, 'product_id' => $productId];

        // The same question was answered before: use that answer, free and without counting towards any limit
        if (($saved = $this->savedAnswer($owner, $feature, $model, $inputKey)) !== null) {
            return $saved;
        }

        if ($reason = $this->refusal($seller, $feature, $productId)) {
            throw new AiRequestFailed($reason);
        }

        return $this->execute($owner, $feature, $model, $request, $inputKey);
    }

    // --- Staff (blog drafts): the blog.ai permission, a daily limit per admin, and the same site-wide cap ---

    public function staffDailyLimit(): int
    {
        return (int) config('ai.staff_daily_limit', 30);
    }

    public function staffUsedToday(Admin $admin): int
    {
        return AiRequest::where('admin_id', $admin->id)
            ->where('status', AiRequest::SUCCEEDED)
            ->where('created_at', '>=', $this->startOfToday())
            ->count();
    }

    public function staffRemainingToday(Admin $admin): int
    {
        return max(0, $this->staffDailyLimit() - $this->staffUsedToday($admin));
    }

    /**
     * Why this staff request may not run, or null when it may.
     */
    public function staffRefusal(Admin $admin): ?string
    {
        if (! $this->configured()) {
            return 'AI is not set up on this site (AI_PROVIDER and AI_API_KEY in .env).';
        }

        if (! $admin->can(AdminPermissions::BLOG_AI)) {
            return 'You do not have permission to use AI for the blog.';
        }

        if ($this->staffRemainingToday($admin) <= 0) {
            return 'You have used all your AI drafts for today. It resets at midnight.';
        }

        if ($this->siteUsedToday() >= (int) config('ai.daily_limit_total')) {
            return 'AI is busy today. Please try again tomorrow.';
        }

        return null;
    }

    /**
     * Run one AI request for a member of staff after the checks, logging how it went.
     *
     * @param  callable(): array<mixed>  $request
     * @return array<mixed>
     *
     * @throws AiRequestFailed when refused or when the provider fails
     */
    public function runForStaff(Admin $admin, string $feature, string $model, callable $request, ?string $inputKey = null): array
    {
        if (($saved = $this->savedAnswer(['admin_id' => $admin->id], $feature, $model, $inputKey)) !== null) {
            return $saved;
        }

        if ($reason = $this->staffRefusal($admin)) {
            throw new AiRequestFailed($reason);
        }

        return $this->execute(['admin_id' => $admin->id], $feature, $model, $request, $inputKey);
    }

    /**
     * A fingerprint of the exact question: model, instructions, prompt, photos and answer format. Two requests with
     * the same key would get the same kind of answer, so a saved one can be used instead.
     *
     * @param  list<AiImage>  $images
     * @param  array<mixed>  $schema
     */
    public static function inputKey(string $model, string $instructions, string $prompt, array $images, array $schema): string
    {
        return hash('sha256', (string) json_encode([
            $model,
            $instructions,
            $prompt,
            array_map(fn (AiImage $image) => hash('sha256', $image->base64), $images),
            $schema,
        ]));
    }

    /**
     * The answer just returned has reached the person who asked, so it will not be reused for anyone else.
     */
    public function markDelivered(?AiRequest $request = null): void
    {
        $request ??= $this->lastRequest;

        if ($request && $request->delivered_at === null) {
            $request->forceFill(['delivered_at' => now()])->save();
        }
    }

    /**
     * An answer saved for this exact question in the last SAVED_ANSWER_DAYS days that never reached anyone (it came
     * back after the page stopped waiting), logged as reused; or null. Answers already shown are not reused, so
     * asking again still gives a fresh version.
     *
     * @param  array{seller_profile_id?: int, admin_id?: int, product_id?: int|null}  $owner
     * @return array<mixed>|null
     */
    protected function savedAnswer(array $owner, string $feature, string $model, ?string $inputKey): ?array
    {
        if ($inputKey === null) {
            return null;
        }

        $saved = AiRequest::where('feature', $feature)
            ->where('input_key', $inputKey)
            ->where('status', AiRequest::SUCCEEDED)
            ->whereNotNull('response')
            ->whereNull('delivered_at')
            ->where('created_at', '>=', now()->subDays(self::SAVED_ANSWER_DAYS))
            ->latest('id')
            ->first();

        if (! $saved || ! is_array($saved->response)) {
            return null;
        }

        $this->log($owner, $feature, $model, AiRequest::REUSED, hrtime(true), null, $inputKey);
        $this->lastRequest = $saved;

        return $saved->response;
    }

    /**
     * @param  array{seller_profile_id?: int, admin_id?: int, product_id?: int|null}  $owner
     * @param  callable(): array<mixed>  $request
     * @return array<mixed>
     */
    protected function execute(array $owner, string $feature, string $model, callable $request, ?string $inputKey = null): array
    {
        $started = hrtime(true);
        $this->lastRequest = null;
        try {
            $result = $request();
        } catch (Throwable $e) {
            $this->log($owner, $feature, $model, AiRequest::FAILED, $started, mb_substr($e->getMessage(), 0, 500), $inputKey);

            throw $e instanceof AiRequestFailed ? $e : new AiRequestFailed('AI could not help this time.', previous: $e);
        }

        // Every answer is kept, so the same question is never paid for twice
        $this->lastRequest = $this->log($owner, $feature, $model, AiRequest::SUCCEEDED, $started, null, $inputKey, $result);

        return $result;
    }

    protected function siteUsedToday(): int
    {
        return AiRequest::where('status', AiRequest::SUCCEEDED)->where('created_at', '>=', $this->startOfToday())->count();
    }

    /**
     * @param  array{seller_profile_id?: int, admin_id?: int, product_id?: int|null}  $owner
     * @param  array<mixed>|null  $response
     */
    protected function log(array $owner, string $feature, string $model, string $status, int $started, ?string $error = null, ?string $inputKey = null, ?array $response = null): AiRequest
    {
        return AiRequest::create([
            'seller_profile_id' => $owner['seller_profile_id'] ?? null,
            'admin_id' => $owner['admin_id'] ?? null,
            'product_id' => $owner['product_id'] ?? null,
            'feature' => $feature,
            'model' => mb_substr($model, 0, 100),
            'input_key' => $inputKey,
            'status' => $status,
            'error' => $error,
            'response' => $response,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);
    }

    /**
     * Midnight India time, in the app's own timezone for comparing with created_at.
     */
    protected function startOfToday(): CarbonInterface
    {
        return now('Asia/Kolkata')->startOfDay()->setTimezone(config('app.timezone'));
    }
}

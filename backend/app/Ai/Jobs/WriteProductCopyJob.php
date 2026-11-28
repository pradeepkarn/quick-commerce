<?php

namespace App\Ai\Jobs;

use App\Ai\AiAccess;
use App\Ai\Exceptions\AiRequestFailed;
use App\Ai\Services\ProductCopyWriter;
use App\Ai\Support\AiBackground;
use App\Ai\Support\ProductCopyResult;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes a product's title, description and highlights from its photos, off the page request. A slow AI provider
 * then cannot time out the seller's page; the wizard shows progress and picks the answer up when it is ready.
 *
 * Stale jobs never cost an AI request: if the page has stopped waiting, or the job starts too late for its answer
 * to arrive before the page gives up, it ends without calling the provider.
 */
class WriteProductCopyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Never repeated: a second try would be a second paid AI request */
    public int $tries = 1;

    public int $timeout;

    public int $queuedAt;

    public function __construct(
        public string $token,
        public int $sellerProfileId,
        public int $productId,
        public bool $background = true,
        // What the seller told AI about the photos (App\Ai\Support\SellerNote)
        public ?string $note = null,
    ) {
        $this->timeout = self::providerTimeout() + 30;
        $this->queuedAt = now()->getTimestamp();
    }

    /**
     * Seconds the provider may take in the background.
     */
    public static function providerTimeout(): int
    {
        return AiBackground::providerTimeout();
    }

    /**
     * Seconds the seller's page waits in all, from the click.
     */
    public static function pageWaitSeconds(): int
    {
        return AiBackground::pageWaitSeconds();
    }

    public function handle(): void
    {
        // Nobody is waiting any more (the page gave up, or the answer is already in)
        if (! ProductCopyResult::isWaiting($this->token)) {
            return;
        }

        // Started so late that the provider could not answer before the page gives up: do not pay for it
        if ($this->background && AiBackground::startedTooLate($this->queuedAt)) {
            Log::warning('AI product copy job started too late and was skipped', ['waited_seconds' => now()->getTimestamp() - $this->queuedAt, 'product_id' => $this->productId]);
            ProductCopyResult::fail($this->token, 'AI was busy and could not start in time. Please try again.');

            return;
        }

        $seller = SellerProfile::find($this->sellerProfileId);
        $product = Product::find($this->productId);
        if (! $seller || ! $product) {
            ProductCopyResult::fail($this->token, 'This product is no longer available.');

            return;
        }

        // In the background the page is not waiting on this request, so the provider gets longer than a page allows
        if ($this->background) {
            config(['ai.timeout' => self::providerTimeout()]);
        }

        try {
            $copy = app(ProductCopyWriter::class)->write($seller, $product, $this->note);
        } catch (AiRequestFailed $e) {
            ProductCopyResult::fail($this->token, $e->getMessage());

            return;
        }

        // Still waited for: the page shows it, so it is delivered. If the page gave up meanwhile, the answer stays
        // saved and undelivered, and answers the same question next time without paying again.
        if (ProductCopyResult::isWaiting($this->token)) {
            ProductCopyResult::succeed($this->token, $copy);
            app(AiAccess::class)->markDelivered();
        }
    }

    /**
     * The worker died or the job ran out of time: tell the page instead of leaving it waiting.
     */
    public function failed(?Throwable $e): void
    {
        ProductCopyResult::fail($this->token, 'AI could not finish writing this product. Please try again, or write it yourself.');
    }
}

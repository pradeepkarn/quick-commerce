<?php

namespace App\Catalog\Jobs;

use App\Catalog\Enums\ProductVideoStatus;
use App\Catalog\Models\ProductVideo;
use App\Catalog\Services\ProductVideoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Converts an uploaded product video off the request (docs/prompts/product-videos.md).
 */
class ProcessProductVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Converting is not retried: a file that failed once fails again, and the seller is told why */
    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $productVideoId) {}

    public function handle(ProductVideoService $videos): void
    {
        $video = ProductVideo::find($this->productVideoId);

        if ($video) {
            $videos->process($video);
        }
    }

    /**
     * A worker that died or timed out still leaves the seller a clear answer instead of "processing" forever.
     */
    public function failed(?Throwable $e): void
    {
        ProductVideo::whereKey($this->productVideoId)
            ->where('status', ProductVideoStatus::Processing)
            ->update(['status' => ProductVideoStatus::Failed, 'error' => 'Processing took too long. Try a shorter or smaller video.', 'processed_at' => now()]);
    }
}

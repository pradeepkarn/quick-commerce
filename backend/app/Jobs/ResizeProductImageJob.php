<?php

namespace App\Jobs;

use App\Models\ProductImage;
use App\Services\ProductImageResizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Resizes a newly uploaded product photo off the request. images:resize-products catches any it misses.
 */
class ResizeProductImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public int $productImageId) {}

    public function handle(ProductImageResizer $resizer): void
    {
        $image = ProductImage::find($this->productImageId);

        if ($image && $image->resized_widths === null) {
            $resizer->resize($image);
        }
    }
}

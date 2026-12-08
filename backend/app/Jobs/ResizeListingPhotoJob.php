<?php

namespace App\Jobs;

use App\Models\ListingPhoto;
use App\Services\ProductImageResizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Resizes a store's own listing photo off the request, so customer thumbnails load a small WebP copy.
 */
class ResizeListingPhotoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public int $listingPhotoId) {}

    public function handle(ProductImageResizer $resizer): void
    {
        $photo = ListingPhoto::query()->whereNull('removed_at')->find($this->listingPhotoId);

        if ($photo && $photo->resized_widths === null) {
            $resizer->resize($photo);
        }
    }
}

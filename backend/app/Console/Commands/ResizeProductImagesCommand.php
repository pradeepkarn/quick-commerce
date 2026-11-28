<?php

namespace App\Console\Commands;

use App\Models\ProductImage;
use App\Services\ProductImageResizer;
use Illuminate\Console\Command;

class ResizeProductImagesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'images:resize-products
        {--all : Regenerate every image, not only those never processed}
        {--limit=0 : Stop after this many images (0 = no limit)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Write resized WebP copies of product photos (backfill, and a safety net for missed upload jobs)';

    /**
     * Execute the console command.
     */
    public function handle(ProductImageResizer $resizer): int
    {
        $limit = (int) $this->option('limit');
        $query = ProductImage::query()->orderBy('id');

        if (! $this->option('all')) {
            $query->whereNull('resized_widths');
        }

        $processed = 0;
        $resized = 0;

        foreach ($query->lazyById(100) as $image) {
            if ($this->option('all')) {
                $resizer->deleteResized($image);
            }

            if ($resizer->resize($image) !== []) {
                $resized++;
            }

            if (++$processed === $limit) {
                break;
            }
        }

        $this->info("Processed {$processed} image(s); {$resized} resized, the rest skipped (SVG, missing or unreadable).");

        return self::SUCCESS;
    }
}

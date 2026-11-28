<?php

namespace App\Console\Commands;

use App\Content\Models\ContentMedia;
use App\Content\Models\ContentPage;
use App\Content\Services\ContentMediaResizer;
use App\Content\Services\PageResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ResizeContentMediaCommand extends Command
{
    protected $signature = 'images:resize-content
        {--all : Regenerate every image, not only those never processed}';

    protected $description = 'Write smaller WebP copies of banner and tile images (backfill for images uploaded before this existed)';

    public function handle(ContentMediaResizer $resizer): int
    {
        $processed = 0;
        $resized = 0;

        foreach (ContentMedia::query()->orderBy('id')->lazyById(100) as $media) {
            if (! $this->option('all') && array_key_exists('webp_widths', $media->variants ?? [])) {
                continue;
            }
            if ($this->option('all')) {
                $resizer->deleteResized($media);
            }
            if ($resizer->resize($media) !== []) {
                $resized++;
            }
            $processed++;
        }

        // Published pages are cached with their image links; drop them so the new sizes are used
        if ($resized > 0) {
            foreach (ContentPage::query()->pluck('slug') as $slug) {
                Cache::forget(PageResolver::cacheKey((string) $slug));
            }
        }

        $this->info("Processed {$processed} image(s); {$resized} got smaller copies, the rest were already small or unreadable.");

        return self::SUCCESS;
    }
}

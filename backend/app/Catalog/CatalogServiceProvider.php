<?php

namespace App\Catalog;

use App\Catalog\Contracts\CatalogReadInterface;
use App\Catalog\Contracts\VerticalLookupInterface;
use App\Catalog\Contracts\VideoTranscoder;
use App\Catalog\Listeners\MergeGuestReelLikesOnLogin;
use App\Catalog\Services\CatalogReadService;
use App\Catalog\Services\VerticalLookupService;
use App\Catalog\Support\FfmpegVideoTranscoder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class CatalogServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        VerticalLookupInterface::class => VerticalLookupService::class,
        CatalogReadInterface::class => CatalogReadService::class,
        VideoTranscoder::class => FfmpegVideoTranscoder::class,
    ];

    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Reel likes a guest gave move to the account on sign-in (docs/prompts/product-videos.md, V3b)
        Event::listen(Login::class, MergeGuestReelLikesOnLogin::class);
    }
}

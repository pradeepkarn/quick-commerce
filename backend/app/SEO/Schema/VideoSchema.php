<?php

namespace App\SEO\Schema;

use App\Catalog\Models\ProductVideo;
use App\Models\Product;

/**
 * schema.org VideoObject for a product's approved video (docs/prompts/product-videos.md, V2), beside the page's
 * Product. Returns null when the video lacks what Google requires (a file and a poster).
 */
class VideoSchema
{
    /**
     * @return array<string, mixed>|null
     */
    public static function build(ProductVideo $video, Product $product): ?array
    {
        $contentUrl = $video->url();
        $thumbnail = $video->posterUrl();
        if (! $video->isReady() || ! $video->isApproved() || $contentUrl === null || $thumbnail === null) {
            return null;
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'VideoObject',
            'name' => $product->title,
            'description' => JsonLd::text($product->description, 2000)
                ?? JsonLd::text(implode('. ', array_filter((array) $product->highlights)), 2000)
                ?? 'Video of '.$product->title,
            'thumbnailUrl' => [$thumbnail],
            'contentUrl' => $contentUrl,
            'uploadDate' => ($video->processed_at ?? $video->created_at)?->toIso8601String(),
        ];

        if (($duration = $video->isoDuration()) !== null) {
            $schema['duration'] = $duration;
        }

        return array_filter($schema, fn ($value) => $value !== null);
    }
}

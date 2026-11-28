<?php

namespace App\SEO\Schema;

use App\Blog\Models\BlogPost;

/**
 * schema.org BlogPosting for a blog post page.
 */
class BlogPostingSchema
{
    /**
     * @return array<string, mixed>
     */
    public static function build(BlogPost $post, ?string $imageUrl): array
    {
        $publisher = OrganizationSchema::build();
        unset($publisher['@context']);

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => JsonLd::text($post->title, 110),
            'description' => JsonLd::text($post->summary(300), 300),
            'image' => $imageUrl,
            'url' => $post->url(),
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $post->url()],
            'datePublished' => $post->published_at?->toIso8601String(),
            'dateModified' => ($post->updated_at ?? $post->published_at)?->toIso8601String(),
            'author' => ['@type' => 'Organization', 'name' => $publisher['name'] ?? config('app.name')],
            'publisher' => $publisher,
            'keywords' => $post->tags->pluck('name')->implode(', ') ?: null,
        ], fn ($value) => $value !== null && $value !== '');
    }
}

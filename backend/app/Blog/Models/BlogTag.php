<?php

namespace App\Blog\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A blog tag. Its page is kept out of search engines until it has MIN_INDEXABLE_POSTS visible posts.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, BlogPost> $posts
 * @property-read int|null $posts_count Loaded by withCount('posts')
 * @property-read int|null $visible_posts_count Loaded by withCount() of visible posts
 */
class BlogTag extends Model
{
    public const MIN_INDEXABLE_POSTS = 3;

    protected $fillable = ['name', 'slug', 'description'];

    /**
     * @return BelongsToMany<BlogPost, $this>
     */
    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(BlogPost::class, 'blog_post_tag');
    }

    /**
     * The tag with this name, created when new. Names are matched ignoring case and spaces at the ends.
     */
    public static function findOrCreateByName(string $name): ?self
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
        $slug = Str::slug($name);
        if ($name === '' || $slug === '') {
            return null;
        }

        return self::firstOrCreate(['slug' => Str::limit($slug, 70, '')], ['name' => Str::limit($name, 60, '')]);
    }

    public function url(): string
    {
        return route('blog.tag', ['slug' => $this->slug]);
    }
}

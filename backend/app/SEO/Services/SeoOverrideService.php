<?php

namespace App\SEO\Services;

use App\Content\Models\ContentMedia;
use App\Http\Controllers\SitemapController;
use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\Models\SeoOverride;
use App\SEO\Models\SeoSetting;
use App\SEO\SeoData;
use App\Services\AdminActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Reads and writes the SEO an admin set for one page (product, category, vertical, seller store or fixed page).
 */
class SeoOverrideService
{
    public const TITLE_MAX = 120;

    public const DESCRIPTION_MAX = 320;

    /** @var array<string, SeoOverride|null> */
    protected array $memo = [];

    public function __construct(
        protected SeoDefaults $defaults
    ) {}

    public function find(SeoSubjectType $type, string|int $key): ?SeoOverride
    {
        $memoKey = $type->value.':'.$key;

        if (! array_key_exists($memoKey, $this->memo)) {
            $this->memo[$memoKey] = SeoOverride::where('subject_type', $type)
                ->where('subject_key', (string) $key)
                ->first();
        }

        return $this->memo[$memoKey];
    }

    /**
     * Save an admin's SEO for a page. Empty fields mean "automatic"; with every field empty and indexing on, the
     * override is removed.
     *
     * @throws InvalidArgumentException when the share image is not in the media library
     */
    public function save(SeoSubjectType $type, string|int $key, ?string $title, ?string $description, bool $noindex, ?int $adminId = null, ?int $ogMediaId = null): ?SeoOverride
    {
        $title = $this->clean($title, self::TITLE_MAX);
        $description = $this->clean($description, self::DESCRIPTION_MAX);

        if ($ogMediaId !== null && ! ContentMedia::whereKey($ogMediaId)->exists()) {
            throw new InvalidArgumentException('That image is no longer in the media library.');
        }

        if ($title === null && $description === null && ! $noindex && $ogMediaId === null) {
            $this->clear($type, $key);

            return null;
        }

        return DB::transaction(function () use ($type, $key, $title, $description, $noindex, $adminId, $ogMediaId) {
            $existing = $this->find($type, $key);
            $old = $existing ? $this->loggedFields($existing) : null;

            $override = SeoOverride::updateOrCreate(
                ['subject_type' => $type, 'subject_key' => (string) $key],
                ['title' => $title, 'description' => $description, 'noindex' => $noindex, 'og_media_id' => $ogMediaId, 'updated_by' => $adminId]
            );

            $this->memo[$type->value.':'.$key] = $override;
            $this->forgetCaches($type);

            AdminActivityLogger::log('seo.override_saved', $override, [
                'subject' => $type->value.':'.$key,
                'old' => $old,
                'new' => $this->loggedFields($override),
            ]);

            return $override;
        });
    }

    /**
     * Back to automatic SEO for a page.
     */
    public function clear(SeoSubjectType $type, string|int $key): void
    {
        $existing = $this->find($type, $key);
        if (! $existing) {
            return;
        }

        $old = $this->loggedFields($existing);
        $existing->delete();
        $this->memo[$type->value.':'.$key] = null;
        $this->forgetCaches($type);

        AdminActivityLogger::log('seo.override_cleared', null, [
            'subject' => $type->value.':'.$key,
            'old' => $old,
        ]);
    }

    /**
     * Keys of the pages of one kind that an admin hid from search engines.
     *
     * @return list<string>
     */
    public function noindexKeys(SeoSubjectType $type): array
    {
        return array_values(array_map(
            strval(...),
            SeoOverride::where('subject_type', $type)->where('noindex', true)->pluck('subject_key')->all()
        ));
    }

    /**
     * The page an override is for: its name, storefront path and automatic title/description. Null when the
     * record does not exist (or the route is not an editable fixed page).
     *
     * @return array{name: string, path: ?string, default_title: string, default_description: ?string}|null
     */
    public function describe(SeoSubjectType $type, string|int $key): ?array
    {
        return match ($type) {
            SeoSubjectType::Product => $this->describeProduct($key),
            SeoSubjectType::Category => ($category = $this->findModel(Category::class, $key))
                ? $this->described($category->name, route('products.index', ['category' => $category->slug], false), $this->defaults->category($category))
                : null,
            SeoSubjectType::Vertical => ($vertical = $this->findModel(Vertical::class, $key))
                ? $this->described($vertical->name, route('products.index', ['vertical' => $vertical->slug], false), $this->defaults->vertical($vertical))
                : null,
            SeoSubjectType::Seller => ($seller = $this->findModel(SellerProfile::class, $key))
                ? $this->described($seller->store_name, $seller->store_slug ? route('sellers.show', ['slug' => $seller->store_slug], false) : null, $this->defaults->seller($seller))
                : null,
            SeoSubjectType::Route => isset(SeoSubjectType::ROUTES[(string) $key])
                ? $this->described(SeoSubjectType::ROUTES[(string) $key], route((string) $key, [], false), $this->defaults->route((string) $key))
                : null,
        };
    }

    /**
     * @return array{name: string, path: ?string, default_title: string, default_description: ?string}|null
     */
    protected function describeProduct(string|int $key): ?array
    {
        $product = $this->findModel(Product::class, $key);
        if (! $product) {
            return null;
        }

        $product->loadMissing(['brand', 'variants']);
        $upid = $product->variants->first()?->upid;
        $path = $upid ? route('product.show', ['slug' => $product->slug, 'upid' => $upid], false) : null;

        return $this->described($product->title, $path, $this->defaults->product($product));
    }

    /**
     * @param  array{title: string, description: ?string}  $defaults
     * @return array{name: string, path: ?string, default_title: string, default_description: ?string}
     */
    protected function described(string $name, ?string $path, array $defaults): array
    {
        return [
            'name' => $name,
            'path' => $path,
            'default_title' => $defaults['title'],
            'default_description' => $defaults['description'],
        ];
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    protected function findModel(string $class, string|int $key)
    {
        return ctype_digit((string) $key) ? $class::query()->whereKey((int) $key)->first() : null;
    }

    /**
     * Plain text on one line, without HTML, within the column's length.
     */
    protected function clean(?string $text, int $max): ?string
    {
        $text = SeoData::plainText($text);

        return $text === null ? null : Str::limit($text, $max, '');
    }

    /**
     * @return array{title: ?string, description: ?string, noindex: bool, og_media_id: ?int}
     */
    protected function loggedFields(SeoOverride $override): array
    {
        return ['title' => $override->title, 'description' => $override->description, 'noindex' => $override->noindex, 'og_media_id' => $override->og_media_id];
    }

    /**
     * Where the SEO module uses a media library image as a share image, for the media library's delete check.
     *
     * @return list<string>
     */
    public function mediaUsages(int $mediaId): array
    {
        $usages = SeoOverride::where('og_media_id', $mediaId)->get()
            ->map(fn (SeoOverride $override) => 'SEO share image of '.($this->describe($override->subject_type, $override->subject_key)['name'] ?? $override->subject_type->label()))
            ->all();

        if (SeoSetting::where('default_og_media_id', $mediaId)->exists()) {
            $usages[] = 'SEO default share image';
        }

        return array_values($usages);
    }

    /**
     * An override changes what the sitemap lists (noindex pages leave it).
     */
    protected function forgetCaches(SeoSubjectType $type): void
    {
        SitemapController::clearCache(match ($type) {
            SeoSubjectType::Product => 'products',
            SeoSubjectType::Category, SeoSubjectType::Vertical => 'categories',
            SeoSubjectType::Seller => 'sellers',
            SeoSubjectType::Route => 'pages',
        });
    }
}

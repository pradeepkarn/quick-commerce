<?php

namespace App\CatalogImport\Sources;

use App\CatalogImport\Contracts\CatalogSource;
use App\CatalogImport\DTOs\SourceBrand;
use App\CatalogImport\DTOs\SourceCategory;
use App\CatalogImport\DTOs\SourceImage;
use App\CatalogImport\DTOs\SourceProduct;
use App\CatalogImport\DTOs\SourceSeller;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * originitems.com: a phpMyAdmin-managed MySQL database read through a Laravel connection.
 *
 *  - sellers: vendors
 *  - brands and categories: pages rows, page_group "brand" / "product-category" (categories nest by page_id)
 *  - products: products (single-variant; mrp and price in rupees, weight in kg, l/b/h in cm, hsn and gst)
 *  - category links: product_category_mappings
 *  - images: product_media, relative paths like uploads/media/sellers/4/products/SKU-0.webp, read from the old
 *    site's public folder when it is on this machine, otherwise downloaded from the live site
 */
class OriginItemsSource implements CatalogSource
{
    /**
     * @param  array{connection: string, images: array{local_root: ?string, base_url: ?string, skip_suffixes: list<string>}, content?: ?string}  $config
     */
    public function __construct(protected array $config) {}

    public function key(): string
    {
        return 'originitems';
    }

    public function sellers(): iterable
    {
        foreach ($this->db()->table('vendors')->orderBy('id')->get() as $vendor) {
            yield new SourceSeller((string) $vendor->id, (string) $vendor->name);
        }
    }

    public function brands(): iterable
    {
        foreach ($this->db()->table('pages')->where('page_group', 'brand')->whereNull('deleted_at')->orderBy('id')->get() as $brand) {
            yield new SourceBrand((string) $brand->id, trim((string) $brand->title));
        }
    }

    public function categories(): iterable
    {
        $rows = $this->db()->table('pages')->where('page_group', 'product-category')->whereNull('deleted_at')->orderBy('id')->get();

        foreach ($rows as $category) {
            $parent = (int) $category->page_id;

            yield new SourceCategory((string) $category->id, trim((string) $category->title), $parent > 0 ? (string) $parent : null);
        }
    }

    public function products(): iterable
    {
        $categoryIds = $this->db()->table('product_category_mappings')
            ->where('status', 1)
            ->orderBy('display_order')
            ->get(['product_id', 'category_id'])
            ->groupBy('product_id');

        $media = $this->db()->table('product_media')
            ->orderBy('product_id')
            ->orderBy('display_order')
            ->get()
            ->groupBy('product_id');

        $products = $this->db()->table('products')->whereNull('deleted_at')->orderBy('id')->get();
        $content = $this->content();

        foreach ($products as $row) {
            [$description, $highlights] = $this->splitDescription((string) $row->description, (string) $row->title);
            $sku = trim((string) $row->sku);
            $clean = $content['products'][$sku] ?? [];
            $price = $this->paise($row->price);
            $mrp = max($price, $this->paise($row->mrp));
            $dimensions = ((float) $row->l > 0 && (float) $row->b > 0 && (float) $row->h > 0)
                ? ['length' => (float) $row->l, 'width' => (float) $row->b, 'height' => (float) $row->h]
                : null;

            yield new SourceProduct(
                externalId: (string) $row->id,
                sku: $sku,
                title: trim((string) ($clean['title'] ?? $row->title)),
                description: $clean['description'] ?? $description,
                highlights: $clean['highlights'] ?? $highlights,
                sellerId: (string) $row->vendor_id,
                brandId: $row->brand_id ? (string) $row->brand_id : null,
                categoryIds: array_values(($categoryIds->get($row->id) ?? collect())->pluck('category_id')->map(fn ($id) => (string) $id)->all()),
                mrpPaise: $mrp,
                pricePaise: $price,
                stock: $row->stock !== null ? max(0, (int) $row->stock) : null,
                weightKg: (float) $row->weight > 0 ? (float) $row->weight : null,
                dimensionsCm: $dimensions,
                hsn: filled($row->hsn) ? trim((string) $row->hsn) : null,
                gstRate: $row->gst !== null ? (float) $row->gst : null,
                barcode: null,
                isActive: (int) $row->is_active === 1 && (int) $row->status === 1 && ! in_array($sku, $content['hidden'], true),
                images: $this->images($media->get($row->id) ?? collect()),
                personalisation: $clean['personalisation'] ?? null,
            );
        }
    }

    /**
     * The mapping's content file: clean text by SKU, and SKUs held back from sale.
     *
     * @return array{products: array<string, array{title?: string, description?: string, highlights?: list<string>, personalisation?: array{fields: list<array<string, mixed>>}}>, hidden: list<string>}
     */
    protected function content(): array
    {
        $file = $this->config['content'] ?? null;
        $content = $file && is_file($file) ? require $file : [];

        return [
            'products' => (array) ($content['products'] ?? []),
            'hidden' => array_values(array_map('strval', (array) ($content['hidden'] ?? []))),
        ];
    }

    public function imageAvailable(SourceImage $image): bool
    {
        $local = $this->localPath($image);
        if ($local !== null) {
            return true;
        }

        $url = $this->url($image);

        return $url !== null && rescue(fn () => Http::timeout(15)->head($url)->successful(), false, false);
    }

    public function imageContents(SourceImage $image): ?string
    {
        $local = $this->localPath($image);
        if ($local !== null) {
            return (string) file_get_contents($local);
        }

        $url = $this->url($image);
        if ($url === null) {
            return null;
        }

        $response = rescue(fn () => Http::timeout(30)->get($url), null, false);

        return $response?->successful() ? $response->body() : null;
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return list<SourceImage>
     */
    protected function images($rows): array
    {
        $skip = $this->config['images']['skip_suffixes'];
        $images = [];

        foreach ($rows as $row) {
            $name = pathinfo((string) $row->url, PATHINFO_FILENAME);
            foreach ($skip as $suffix) {
                if (str_ends_with($name, $suffix)) {
                    continue 2;
                }
            }

            $images[] = new SourceImage((string) $row->id, ltrim((string) $row->url, '/'), (int) $row->is_main === 1, (int) $row->display_order);
        }

        return $images;
    }

    /**
     * The source writes descriptions either as plain text (often just the title again) or as HTML with a bullet
     * list of "Feature: detail" points. Bullets become highlights; the rest becomes plain text, or null when
     * it only repeats the title.
     *
     * @return array{0: ?string, 1: list<string>}
     */
    protected function splitDescription(string $html, string $title): array
    {
        $highlights = [];
        if (preg_match_all('#<li[^>]*>(.*?)</li>#is', $html, $matches)) {
            foreach ($matches[1] as $item) {
                $text = $this->plain($item);
                if ($text !== '') {
                    $highlights[] = $text;
                }
            }
            $html = (string) preg_replace('#<(ul|ol)[^>]*>.*?</\1>#is', ' ', $html);
        }

        $text = $this->plain($html);
        if ($text === '' || strcasecmp($text, trim($title)) === 0) {
            $text = null;
        }

        return [$text, $highlights];
    }

    protected function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(br|/p|/h\d|/div)[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\s*\n\s*/', "\n", $text);

        return trim($text);
    }

    protected function paise(mixed $rupees): int
    {
        return (int) round((float) $rupees * 100);
    }

    protected function localPath(SourceImage $image): ?string
    {
        $root = $this->config['images']['local_root'] ?? null;
        if (blank($root) || str_contains($image->path, '..')) {
            return null;
        }

        $path = rtrim($root, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $image->path);

        return is_file($path) ? $path : null;
    }

    protected function url(SourceImage $image): ?string
    {
        if (str_starts_with($image->path, 'http://') || str_starts_with($image->path, 'https://')) {
            return $image->path;
        }

        $base = $this->config['images']['base_url'] ?? null;

        return filled($base) ? rtrim($base, '/').'/'.implode('/', array_map('rawurlencode', explode('/', $image->path))) : null;
    }

    protected function db(): ConnectionInterface
    {
        return DB::connection($this->config['connection']);
    }
}

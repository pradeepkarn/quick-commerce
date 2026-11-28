<?php

namespace App\CatalogImport\Services;

use App\CatalogImport\Contracts\CatalogSource;
use App\CatalogImport\DTOs\SourceBrand;
use App\CatalogImport\DTOs\SourceCategory;
use App\CatalogImport\DTOs\SourceImage;
use App\CatalogImport\DTOs\SourceProduct;
use App\CatalogImport\DTOs\SourceSeller;
use App\CatalogImport\Models\CatalogImportEntry;
use App\CatalogImport\Models\CatalogImportLink;
use App\CatalogImport\Models\CatalogImportRun;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Personalisation\PersonalisationRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Imports one source's catalog: brands, the category tree (parents as categories, the product's own category as
 * a vertical with its tax rates), then each product with one variant, the seller's listing and its photos.
 *
 * Every source record is remembered in catalog_import_links, so running again updates what it imported instead
 * of duplicating it. A dry run performs the whole import inside a transaction and rolls it back, so its report
 * is exactly what --apply would do; it writes no image files.
 */
class CatalogImporter
{
    /** @var array<string, mixed> */
    protected array $mapping = [];

    protected CatalogSource $source;

    protected CatalogImportRun $run;

    protected bool $apply = false;

    /** @var list<array<string, mixed>> */
    protected array $entries = [];

    /** @var array<string, int> sellers' source id => seller profile id */
    protected array $sellerIds = [];

    /** @var array<string, int> brands' source id => brand id */
    protected array $brandIds = [];

    /** @var array<string, Vertical> leaf categories' source id => vertical */
    protected array $verticals = [];

    /**
     * Build the configured source for a key such as "originitems".
     *
     * @return array{0: CatalogSource, 1: array<string, mixed>}
     */
    public static function sourceFor(string $key): array
    {
        $mapping = config("catalog_import.{$key}");
        if (! is_array($mapping) || empty($mapping['source'])) {
            throw new InvalidArgumentException("No catalog import is configured as \"{$key}\" (config/catalog_import/{$key}.php).");
        }

        return [app()->make($mapping['source'], ['config' => $mapping]), $mapping];
    }

    /**
     * @param  array<string, mixed>  $mapping
     */
    public function run(CatalogSource $source, array $mapping, bool $apply): CatalogImportRun
    {
        $this->source = $source;
        $this->mapping = $mapping;
        $this->apply = $apply;
        $this->entries = [];
        $this->sellerIds = $this->brandIds = $this->verticals = [];

        $this->run = CatalogImportRun::create([
            'source' => $source->key(),
            'mode' => $apply ? CatalogImportRun::MODE_APPLY : CatalogImportRun::MODE_DRY_RUN,
            'status' => CatalogImportRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        try {
            if ($apply) {
                $this->import();
            } else {
                DB::beginTransaction();
                try {
                    $this->import();
                } finally {
                    DB::rollBack();
                }
            }

            $status = CatalogImportRun::STATUS_COMPLETED;
            $error = null;
        } catch (Throwable $e) {
            report($e);
            $status = CatalogImportRun::STATUS_FAILED;
            $error = $e->getMessage();
        }

        // Written after a dry run's rollback, so its report survives
        foreach (array_chunk($this->entries, 200) as $chunk) {
            CatalogImportEntry::insert($chunk);
        }

        $this->run->update([
            'status' => $status,
            'error' => $error,
            'summary' => $this->summary(),
            'finished_at' => now(),
        ]);

        return $this->run;
    }

    /**
     * Undo an applied run: delete everything it created (photos, listings, variants, products, verticals,
     * categories, brands) and forget their links. Records it only updated keep their newer values.
     */
    public function rollback(CatalogImportRun $run): int
    {
        if ($run->mode !== CatalogImportRun::MODE_APPLY || $run->status !== CatalogImportRun::STATUS_COMPLETED) {
            throw new RuntimeException("Run #{$run->id} is a {$run->mode} run with status {$run->status}; only a completed --apply run can be rolled back.");
        }

        $order = [ProductImage::class, Listing::class, ProductVariant::class, Product::class, Vertical::class, Category::class, Brand::class];
        $created = $run->entries()->where('action', 'created')->whereNotNull('local_id')->get()->groupBy('local_type');
        $deleted = 0;

        DB::transaction(function () use ($order, $created, $run, &$deleted) {
            foreach ($order as $class) {
                foreach (($created->get($class) ?? collect())->sortByDesc('id') as $entry) {
                    $model = $this->findIncludingTrashed($class, (int) $entry->local_id);
                    if (! $model) {
                        continue;
                    }

                    if ($model instanceof ProductImage) {
                        Storage::disk('public')->delete($model->path);
                    }

                    // A hard delete, also for soft-deleting models
                    $model->forceDelete();
                    $deleted++;
                }
            }

            CatalogImportLink::query()->where('created_by_run_id', $run->id)->delete();
            $run->update(['status' => CatalogImportRun::STATUS_ROLLED_BACK]);
        });

        return $deleted;
    }

    protected function import(): void
    {
        $sellers = collect($this->source->sellers())->keyBy('externalId');
        $brands = collect($this->source->brands())->keyBy('externalId');
        $categories = collect($this->source->categories())->keyBy('externalId');
        $products = collect($this->source->products());

        // Source ids are strings; keyBy() turns numeric ones into integer keys
        $this->resolveSellers(array_values(array_map(strval(...), $sellers->keys()->intersect($products->pluck('sellerId')->unique())->all())), $sellers);
        $this->resolveBrands(array_values(array_map(strval(...), $products->pluck('brandId')->filter()->unique()->all())), $brands);
        $this->resolveCategories(array_values(array_map(strval(...), $products->pluck('categoryIds')->flatten()->unique()->all())), $categories);

        foreach ($products as $product) {
            try {
                DB::transaction(fn () => $this->importProduct($product));
            } catch (Throwable $e) {
                $this->entry('product', $product->externalId, 'error', null, "{$product->sku}: {$e->getMessage()}");
            }
        }
    }

    /**
     * @param  list<string>  $ids  source sellers that have products
     * @param  Collection<string, SourceSeller>  $sellers
     */
    protected function resolveSellers(array $ids, $sellers): void
    {
        foreach ($ids as $id) {
            $slug = $this->mapping['sellers'][$id] ?? null;
            $name = $sellers->get($id)->name ?? $id;

            if (blank($slug)) {
                $this->entry('seller', $id, 'skipped', null, "Seller \"{$name}\" is not mapped to a seller here (sellers.{$id} in the mapping): their products are skipped.");

                continue;
            }

            $seller = SellerProfile::query()->where('store_slug', $slug)->first();
            if (! $seller || $seller->status !== SellerStatus::Approved) {
                $this->entry('seller', $id, 'error', null, "Seller \"{$name}\" maps to store \"{$slug}\", which ".($seller ? 'is not approved' : 'does not exist').': their products are skipped.');

                continue;
            }

            $this->sellerIds[$id] = $seller->id;
            $this->entry('seller', $id, 'unchanged', $seller, "\"{$name}\" sells as \"{$seller->store_name}\".");
        }
    }

    /**
     * @param  list<string>  $ids
     * @param  Collection<string, SourceBrand>  $brands
     */
    protected function resolveBrands(array $ids, $brands): void
    {
        foreach ($ids as $id) {
            $name = trim((string) ($this->mapping['brands'][$id] ?? $brands->get($id)->name ?? ''));
            if ($name === '') {
                $this->entry('brand', $id, 'error', null, "Brand {$id} is missing in the source.");

                continue;
            }

            $brand = $this->linked('brand', $id, Brand::class)
                ?? Brand::query()->where('slug', Str::slug($name))->orWhere('name', $name)->first();
            $action = 'unchanged';

            if (! $brand) {
                $brand = Brand::create(['name' => $name, 'status' => BrandStatus::Approved]);
                $action = 'created';
            } elseif ($brand->name !== $name) {
                // The mapping renamed it (e.g. a misspelt source name): follow it, slug included
                $brand->forceFill(['name' => $name, 'slug' => Brand::generateUniqueSlug($name, $brand->id)])->save();
                $action = 'updated';
            }

            $this->link('brand', $id, $brand);
            $this->brandIds[$id] = $brand->id;
            $this->entry('brand', $id, $action, $brand, $name);
        }
    }

    /**
     * Rebuild the source tree: each product category becomes a vertical (with its mapped HSN and GST) under
     * categories named after its parents.
     *
     * @param  list<string>  $ids  source categories that have products
     * @param  Collection<string, SourceCategory>  $categories
     */
    protected function resolveCategories(array $ids, $categories): void
    {
        foreach ($ids as $id) {
            $leaf = $categories->get($id);
            $map = $this->mapping['categories'][$id] ?? [];

            if (! $leaf) {
                $this->entry('category', $id, 'error', null, "Category {$id} is missing in the source.");

                continue;
            }

            if (blank($map['hsn'] ?? null) || ! isset($map['gst'])) {
                $this->entry('category', $id, 'error', null, "\"{$leaf->name}\" has no HSN code or GST rate (categories.{$id} in the mapping): its products are skipped.");

                continue;
            }

            // Parents, outermost first: they become categories here
            $path = $map['category'] ?? $this->ancestorNames($leaf, $categories);
            $parent = null;
            foreach ($path as $name) {
                $parent = $this->category($name, $parent);
            }

            if (! $parent) {
                $parent = $this->category($leaf->name, null);
            }

            $verticalName = $map['vertical'] ?? $leaf->name;
            $vertical = $this->linked('category', $id, Vertical::class)
                ?? Vertical::query()->where('category_id', $parent->id)->where('slug', Str::slug($verticalName))->first();
            $action = 'unchanged';

            if (! $vertical) {
                $vertical = Vertical::create([
                    'category_id' => $parent->id,
                    'name' => $verticalName,
                    'slug' => $this->uniqueSlug(Vertical::class, $verticalName),
                    'hsn_code' => (string) $map['hsn'],
                    'gst_rate' => (float) $map['gst'],
                    'is_active' => true,
                ]);
                $action = 'created';
            } elseif ($vertical->hsn_code !== (string) $map['hsn'] || (float) $vertical->gst_rate !== (float) $map['gst']) {
                $this->entry('category', $id, 'warning', $vertical, "\"{$vertical->name}\" already exists here with HSN {$vertical->hsn_code} / GST {$vertical->gst_rate}%; the mapping says {$map['hsn']} / {$map['gst']}%. Left unchanged.");
            }

            $this->link('category', $id, $vertical);
            $this->verticals[$id] = $vertical;
            $this->entry('category', $id, $action, $vertical, implode(' › ', [...$path, $verticalName])." (HSN {$vertical->hsn_code}, GST {$vertical->gst_rate}%)");
        }
    }

    protected function importProduct(SourceProduct $item): void
    {
        if (! $item->isActive) {
            $this->withdraw($item);

            return;
        }

        $sellerId = $this->sellerIds[$item->sellerId] ?? null;
        $vertical = collect($item->categoryIds)->map(fn ($id) => $this->verticals[$id] ?? null)->filter()->first();
        $brandId = $item->brandId !== null ? ($this->brandIds[$item->brandId] ?? null) : null;

        $missing = array_filter([
            'seller' => $sellerId === null,
            'category' => $vertical === null,
            'brand' => $brandId === null,
            'SKU' => $item->sku === '',
            'price' => $item->pricePaise <= 0,
        ]);
        if ($missing !== []) {
            $this->entry('product', $item->externalId, 'skipped', null, ($item->sku ?: $item->title).': no usable '.implode(', ', array_keys($missing)).'.');

            return;
        }

        $listing = null;
        $product = $this->linked('product', $item->externalId, Product::class);
        if (! $product) {
            // Already here without a link (imported elsewhere, or entered by hand): match by the seller's SKU
            $listing = Listing::query()->where('seller_profile_id', $sellerId)->where('sku', $item->sku)->first();
            $product = $listing?->variant?->product;
        }

        $created = $product === null;
        $qcStatus = ProductQcStatus::tryFrom((string) ($this->mapping['defaults']['qc_status'] ?? 'approved')) ?? ProductQcStatus::Approved;
        $genericName = $this->mapping['categories'][$item->categoryIds[0] ?? '']['generic_name'] ?? Str::singular($vertical->name);

        $attributes = [
            'vertical_id' => $vertical->id,
            'brand_id' => $brandId,
            'title' => Str::limit($item->title, 250, ''),
            'description' => $item->description ?? '',
            'highlights' => $item->highlights,
            'generic_name' => Str::limit($genericName, 120, ''),
            'net_quantity' => $this->mapping['defaults']['net_quantity'] ?? 1,
            'net_quantity_unit' => NetQuantityUnit::tryFrom((string) ($this->mapping['defaults']['net_quantity_unit'] ?? 'count')) ?? NetQuantityUnit::Count,
        ];

        // Made-to-order fields from the import file, only while the product has none: a seller's own edits here win,
        // and fields that break the rules (sensitive details, too many) are left out
        if ($item->personalisation !== null && ($created || empty($product->personalisation))) {
            if (app(PersonalisationRules::class)->passes($item->personalisation)) {
                $attributes['personalisation'] = $item->personalisation;
            } else {
                $this->entry('product', $item->externalId, 'warning', $product, "{$item->sku}: its personalisation fields break the rules (docs/personalisation-rules.md) and were not imported.");
            }
        }

        if ($created) {
            $product = new Product;
            $product->forceFill($attributes + [
                'created_by' => $sellerId,
                'qc_status' => $qcStatus,
                'slug' => $this->productSlug($item, $brandId),
            ])->save();
        } else {
            // Keep the URL in step with the brand and title (the product page 301s an old slug to the new one)
            $base = $this->productSlugBase($item, $brandId);
            if (! preg_match('/^'.preg_quote($base, '/').'(-\d+)?$/', (string) $product->slug)) {
                $attributes['slug'] = $this->uniqueSlug(Product::class, $base, $product->id);
            }

            $product->forceFill($attributes);
            if ($product->isDirty()) {
                $product->save();
            }
        }
        $this->link('product', $item->externalId, $product);

        $variant = $listing->variant ?? $product->variants()->withTrashed()->orderBy('id')->first();
        if (! $variant) {
            $variant = $product->variants()->create(['variant_attributes' => [], 'qc_status' => VariantQcStatus::Approved]);
            $this->entry('variant', $item->externalId, 'created', $variant);
        }
        if ($variant->trashed()) {
            $variant->restore();
        }
        $variant->forceFill([
            'weight' => $item->weightKg,
            'dimensions' => $item->dimensionsCm,
            'barcode' => $item->barcode ?: $variant->barcode,
        ])->save();

        $stock = $item->stock;
        $maxStock = $this->mapping['defaults']['max_stock'] ?? null;
        if ($stock !== null && filled($maxStock)) {
            $stock = min($stock, (int) $maxStock);
        }

        $listing ??= Listing::query()->where('seller_profile_id', $sellerId)->where('product_variant_id', $variant->id)->first();
        $listingValues = [
            'sku' => $item->sku,
            'mrp' => $item->mrpPaise,
            'selling_price' => $item->pricePaise,
            'stock' => $stock ?? 0,
            'status' => ListingStatus::Active,
        ];
        if (! $listing) {
            $listing = Listing::create($listingValues + ['seller_profile_id' => $sellerId, 'product_variant_id' => $variant->id]);
            $this->entry('listing', $item->externalId, 'created', $listing);
        } else {
            $listing->fill($listingValues);
            if ($listing->isDirty()) {
                $listing->save();
            }
        }

        $imageCount = $this->importImages($item, $product, $variant);

        if ($item->hsn !== null && $item->hsn !== $vertical->hsn_code) {
            $this->entry('product', $item->externalId, 'warning', $product, "{$item->sku}: the source's HSN is {$item->hsn}; \"{$vertical->name}\" uses {$vertical->hsn_code}.");
        }

        $action = $created ? 'created' : ($product->wasChanged() || $listing->wasChanged() ? 'updated' : 'unchanged');
        $this->entry('product', $item->externalId, $action, $product, "{$item->sku} · ₹".number_format($item->pricePaise / 100, 2)." · {$imageCount} new ".Str::plural('photo', $imageCount));
    }

    /**
     * Copy photos not imported before into the product's images; the first or "main" one is primary.
     */
    protected function importImages(SourceProduct $item, Product $product, ProductVariant $variant): int
    {
        $images = collect($item->images)->sortBy([['isPrimary', 'desc'], ['position', 'asc']])->values();
        $hasPrimary = $product->images()->where('is_primary', true)->exists();
        $count = 0;

        foreach ($images as $index => $image) {
            /** @var SourceImage $image */
            if ($this->linked('image', $image->externalId, ProductImage::class)) {
                continue;
            }

            $path = 'product-images/'.$this->source->key().'/'.basename($image->path);

            if ($this->apply) {
                $contents = $this->source->imageContents($image);
                if ($contents === null || @getimagesizefromstring($contents) === false) {
                    $this->entry('image', $image->externalId, 'error', $product, "{$item->sku}: photo {$image->path} could not be read.");

                    continue;
                }
                Storage::disk('public')->put($path, $contents);
            } elseif (! $this->source->imageAvailable($image)) {
                $this->entry('image', $image->externalId, 'error', $product, "{$item->sku}: photo {$image->path} was not found.");

                continue;
            }

            $productImage = ProductImage::create([
                'product_id' => $product->id,
                'product_variant_id' => null,
                'path' => $path,
                'sort_order' => $image->position,
                'is_primary' => ! $hasPrimary && $index === 0,
                'status' => ProductImageStatus::Live,
            ]);
            $hasPrimary = true;

            $this->link('image', $image->externalId, $productImage);
            $this->entry('image', $image->externalId, 'created', $productImage);
            $count++;
        }

        return $count;
    }

    /**
     * @param  Collection<string, SourceCategory>  $categories
     * @return list<string>
     */
    protected function ancestorNames(SourceCategory $leaf, $categories): array
    {
        $names = [];
        $parentId = $leaf->parentId;

        while ($parentId !== null && ($parent = $categories->get($parentId)) && count($names) < 10) {
            array_unshift($names, $parent->name);
            $parentId = $parent->parentId;
        }

        return $names;
    }

    protected function category(string $name, ?Category $parent): Category
    {
        $category = Category::query()
            ->where('parent_id', $parent?->id)
            ->where(fn ($q) => $q->where('slug', Str::slug($name))->orWhere('name', $name))
            ->first();

        if (! $category) {
            $category = Category::create([
                'parent_id' => $parent?->id,
                'name' => $name,
                'slug' => $this->uniqueSlug(Category::class, $name),
                'is_active' => true,
            ]);
            $this->entry('category', 'path:'.$category->slug, 'created', $category, $name);
        }

        return $category;
    }

    protected function productSlug(SourceProduct $item, int $brandId): string
    {
        return $this->uniqueSlug(Product::class, $this->productSlugBase($item, $brandId));
    }

    /**
     * A record a run created, soft-deleted or not.
     *
     * @param  class-string<Model>  $class
     */
    protected function findIncludingTrashed(string $class, int $id): ?Model
    {
        $query = $class::query();
        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $query->find($id);
    }

    /**
     * A product the source no longer sells (inactive there, or held back by the mapping): never imported, or, when
     * an earlier run brought it in, taken off sale. The product and its photos stay, so selling it again is a
     * re-run once the source or the mapping lets it through.
     */
    protected function withdraw(SourceProduct $item): void
    {
        $product = $this->linked('product', $item->externalId, Product::class);
        if (! $product) {
            $this->entry('product', $item->externalId, 'skipped', null, "{$item->sku}: inactive in the source.");

            return;
        }

        $withdrawn = 0;
        $listings = Listing::query()
            ->whereIn('product_variant_id', $product->variants()->pluck('id'))
            ->where('sku', $item->sku)
            ->where('status', ListingStatus::Active)
            ->get();
        foreach ($listings as $listing) {
            // Saving refreshes the product's buy box, so it leaves the storefront, search and feeds
            $listing->update(['status' => ListingStatus::Inactive]);
            $withdrawn++;
        }

        $this->entry('product', $item->externalId, $withdrawn > 0 ? 'updated' : 'unchanged', $product, "{$item->sku}: not on sale (inactive in the source, or held back by the mapping).");
    }

    /**
     * "{brand}-{title}", without repeating a brand the title already starts with or contains.
     */
    protected function productSlugBase(SourceProduct $item, int $brandId): string
    {
        $brand = (string) Brand::query()->whereKey($brandId)->value('name');

        return Str::limit(Str::slug(Str::contains($item->title, $brand, true) ? $item->title : "{$brand} {$item->title}"), 180, '');
    }

    /**
     * @param  class-string<Model>  $class
     */
    protected function uniqueSlug(string $class, string $text, ?int $ignoreId = null): string
    {
        $base = Str::slug($text) ?: 'item';
        $slug = $base;
        $n = 2;

        while ($class::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = "{$base}-{$n}";
            $n++;
        }

        return $slug;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    protected function linked(string $type, string $externalId, string $class): ?Model
    {
        $link = CatalogImportLink::query()
            ->where('source', $this->source->key())
            ->where('external_type', $type)
            ->where('external_id', $externalId)
            ->where('local_type', $class)
            ->first();

        return $link ? $class::query()->find($link->local_id) : null;
    }

    protected function link(string $type, string $externalId, Model $model): void
    {
        $link = CatalogImportLink::query()->firstOrNew([
            'source' => $this->source->key(),
            'external_type' => $type,
            'external_id' => $externalId,
        ]);

        if (! $link->exists) {
            $link->created_by_run_id = $this->run->id;
        }

        $link->fill(['local_type' => $model::class, 'local_id' => $model->getKey()])->save();
    }

    protected function entry(string $type, string $externalId, string $action, ?Model $model = null, ?string $message = null): void
    {
        $this->entries[] = [
            'run_id' => $this->run->id,
            'external_type' => $type,
            'external_id' => $externalId,
            'action' => $action,
            'local_type' => $model ? $model::class : null,
            'local_id' => $model?->getKey(),
            'message' => $message,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * @return array<string, array<string, int>>
     */
    protected function summary(): array
    {
        $summary = [];
        foreach ($this->entries as $entry) {
            $summary[$entry['external_type']][$entry['action']] = ($summary[$entry['external_type']][$entry['action']] ?? 0) + 1;
        }

        return $summary;
    }
}

<?php

namespace App\Catalog\PhotoRead;

use App\Catalog\Models\PackRead;
use App\Catalog\Services\SellerCatalogService;
use App\Enums\ProductImageStatus;
use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Snap to add (docs/prompts/catalogue-templates.md, T6): keeps the photos, asks the reader, cleans its answer, logs
 * the tokens and cost, and later hands the photos to the product the seller creates.
 */
class PackReadService
{
    /** On, with a key for the chosen provider. Off: the seller app hides Snap to add. */
    public function enabled(): bool
    {
        $provider = (string) config('photo_read.provider');

        return (bool) config('photo_read.enabled') && filled(config("photo_read.providers.{$provider}.key"));
    }

    public function reader(): PackReader
    {
        return match ((string) config('photo_read.provider')) {
            'gemini' => app(GeminiPackReader::class),
            default => throw new InvalidArgumentException('Unknown PHOTO_READ_PROVIDER ['.config('photo_read.provider').'].'),
        };
    }

    /** Reads this seller has left today (the site-wide limit can cut it shorter). */
    public function remainingToday(?SellerProfile $seller): int
    {
        $site = max(0, (int) config('photo_read.daily_limit_site') - PackRead::query()->where('created_at', '>=', today())->count());
        if ($seller === null) {
            return $site;
        }
        $own = max(0, (int) config('photo_read.daily_limit_per_seller') - PackRead::query()
            ->where('seller_profile_id', $seller->id)
            ->where('created_at', '>=', today())
            ->count());

        return min($site, $own);
    }

    /**
     * Read the pack in these photos. Every call that reached the reader is logged, failed ones too.
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws PackReadFailed
     */
    public function read(array $files, ?SellerProfile $seller, User|Admin|null $by, string $source): PackRead
    {
        $reader = $this->reader();
        $folder = 'pack-reads/'.now()->format('Y-m').'/'.Str::lower(Str::random(24));
        $paths = [];
        $photos = [];
        foreach ($files as $i => $file) {
            $ext = strtolower($file->extension() ?: 'jpg');
            $path = $file->storeAs($folder, ($i + 1).'.'.$ext, 'public');
            if ($path === false) {
                throw new PackReadFailed('Could not save the photos. Try again.', 'store failed');
            }
            $paths[] = $path;
            $photos[] = ['mime' => (string) ($file->getMimeType() ?: 'image/jpeg'), 'bytes' => (string) file_get_contents($file->getRealPath())];
        }

        $types = array_map(fn (array $t) => ['id' => $t['id'], 'name' => $t['name'], 'category' => $t['categoryName']], app(SellerCatalogService::class)->productTypes());

        $log = [
            'seller_profile_id' => $seller?->id,
            'user_id' => $by instanceof User ? $by->id : null,
            'admin_id' => $by instanceof Admin ? $by->id : null,
            'source' => $source,
            'provider' => $reader->provider(),
            'model' => $reader->model(),
            'photo_paths' => $paths,
        ];

        try {
            $reading = $reader->read($photos, $types);
        } catch (PackReadFailed $e) {
            PackRead::query()->create($log + [
                'status' => 'failed',
                'error' => mb_substr($e->detail !== '' ? $e->detail : $e->getMessage(), 0, 300),
                'input_tokens' => $e->inputTokens,
                'output_tokens' => $e->outputTokens,
                'cost_micro_usd' => $this->costMicroUsd($reader->model(), $e->inputTokens, $e->outputTokens),
            ]);

            throw $e;
        }

        return PackRead::query()->create($log + [
            'status' => 'read',
            'fields' => PackFields::clean($reading->raw, array_column($types, 'id')),
            'input_tokens' => $reading->inputTokens,
            'output_tokens' => $reading->outputTokens,
            'cost_micro_usd' => $this->costMicroUsd($reader->model(), $reading->inputTokens, $reading->outputTokens),
        ]);
    }

    /** Millionths of a dollar: prices are USD per 1M tokens, so tokens × price. Null for a model with no price. */
    public function costMicroUsd(string $model, int $inputTokens, int $outputTokens): ?int
    {
        // Model names hold dots, so not config('...prices.'.$model)
        $prices = config('photo_read.providers.'.config('photo_read.provider').'.prices');
        $price = is_array($prices) ? ($prices[$model] ?? null) : null;
        if (! is_array($price)) {
            return null;
        }

        return (int) round($inputTokens * (float) $price['input'] + $outputTokens * (float) $price['output']);
    }

    /** This seller's read, not yet used for a product, with its photos still kept. */
    public function unusedRead(SellerProfile $seller, int $id): ?PackRead
    {
        return PackRead::query()
            ->where('seller_profile_id', $seller->id)
            ->where('status', 'read')
            ->whereNull('product_id')
            ->whereNotNull('photo_paths')
            ->find($id);
    }

    /**
     * The photos become the product's photos (the seller took them); the read remembers the product.
     *
     * @param  list<int>|null  $onlyIndexes  Null keeps all read photos; an array keeps only those 0-based indexes.
     */
    public function attach(PackRead $read, Product $product, ProductImageStatus $status = ProductImageStatus::Live, ?array $onlyIndexes = null): int
    {
        $disk = Storage::disk('public');
        $hasPrimary = $product->images()->where('status', ProductImageStatus::Live)->where('is_primary', true)->exists();
        $created = 0;
        foreach ($read->photo_paths ?? [] as $i => $from) {
            if ($onlyIndexes !== null && ! in_array($i, $onlyIndexes, true)) {
                continue;
            }
            if (! $disk->exists($from)) {
                continue;
            }
            $to = 'products/snap/'.$product->id.'-'.Str::lower(Str::random(6)).'-'.($i + 1).'.'.pathinfo($from, PATHINFO_EXTENSION);
            $disk->copy($from, $to);
            ProductImage::query()->create([
                'product_id' => $product->id,
                'sort_order' => $created + 1,
                'path' => $to,
                'is_primary' => $status === ProductImageStatus::Live && ! $hasPrimary && $created === 0,
                'status' => $status,
            ]);
            $created++;
        }
        $read->update(['product_id' => $product->id]);

        return $created;
    }

    /** The read the seller made this product from, for the declaration form to start from what the pack says. */
    public function readForProduct(SellerProfile $seller, Product $product): ?PackRead
    {
        return PackRead::query()
            ->where('seller_profile_id', $seller->id)
            ->where('product_id', $product->id)
            ->latest('id')
            ->first();
    }

    /** Delete the photos of reads that never became a product. @return int reads pruned */
    public function pruneUnused(): int
    {
        $disk = Storage::disk('public');
        $count = 0;
        PackRead::query()
            ->whereNull('product_id')
            ->whereNotNull('photo_paths')
            ->where('created_at', '<', now()->subDays((int) config('photo_read.keep_unused_days', 7)))
            ->each(function (PackRead $read) use ($disk, &$count): void {
                $disk->delete($read->photo_paths ?? []);
                $read->update(['photo_paths' => null]);
                $count++;
            });

        return $count;
    }

    /**
     * What the seller app gets: the cleaned fields and the photos.
     *
     * @return array{readId: string, fields: array<string, array{value: string|int|float|null, sure: bool}>, photos: list<string>}
     */
    public function present(PackRead $read): array
    {
        return [
            'readId' => (string) $read->id,
            'fields' => $read->fields ?? [],
            'photos' => array_map(fn (string $p) => asset('storage/'.$p), $read->photo_paths ?? []),
        ];
    }
}

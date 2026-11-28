<?php

namespace App\Content\Services;

use App\Catalog\Contracts\CatalogReadInterface;
use App\Content\DTOs\PageImportResultDto;
use App\Content\Enums\LinkType;
use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentMedia;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentPageVersion;
use App\Content\Sections\SectionTypeRegistry;
use App\Services\AdminActivityLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Imports a .zip made by PageExportService, usually on another install (local → live).
 *
 * The bundle becomes a new version in the page's history (marked "imported"), and optionally the page's draft. It is
 * never published here: the admin previews it and makes it live from Version History.
 */
class PageImportService
{
    /** Same limit as MediaUploadService */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public const MAX_MANIFEST_BYTES = 2 * 1024 * 1024;

    /** Image types an imported file may be, keyed by what its bytes say it is (never its name) */
    protected const IMAGE_TYPES = [
        IMAGETYPE_PNG => ['ext' => 'png', 'mime' => 'image/png'],
        IMAGETYPE_JPEG => ['ext' => 'jpg', 'mime' => 'image/jpeg'],
        IMAGETYPE_WEBP => ['ext' => 'webp', 'mime' => 'image/webp'],
    ];

    public function __construct(
        protected CatalogReadInterface $catalogRead,
        protected SectionTypeRegistry $typeRegistry,
        protected PagePublishService $publisher
    ) {}

    /**
     * Import a page bundle ZIP archive.
     *
     * With no target page, the bundle's slug decides: an existing page with that slug receives it, otherwise a new
     * draft page is created.
     */
    public function import(
        UploadedFile|string $zipSource,
        ?ContentPage $targetPage = null,
        ?int $adminId = null,
        bool $applyToDraft = true
    ): PageImportResultDto {
        $sourcePath = $zipSource instanceof UploadedFile ? $zipSource->getRealPath() : $zipSource;
        $originalFilename = $zipSource instanceof UploadedFile ? $zipSource->getClientOriginalName() : basename($zipSource);

        if (! $sourcePath || ! file_exists($sourcePath)) {
            throw new InvalidArgumentException('The uploaded file could not be read.');
        }

        $zip = new ZipArchive;
        if ($zip->open($sourcePath) !== true) {
            throw new InvalidArgumentException('This file is not a valid .zip archive.');
        }

        $storedPaths = [];

        try {
            $manifest = $this->readManifest($zip);
            $warnings = [];

            return DB::transaction(function () use (
                $zip, $manifest, $targetPage, $adminId, $applyToDraft, $originalFilename, &$warnings, &$storedPaths
            ) {
                [$mediaIdMapping, $importedMediaCount, $reusedMediaCount] = $this->importMedia(
                    $zip, $manifest['media_map'] ?? [], $warnings, $storedPaths
                );

                $pageMeta = $manifest['page'];
                $page = $targetPage ?? $this->resolveTargetPage($pageMeta);

                $remappedSections = $this->remapSections($manifest['sections'], $mediaIdMapping, $warnings);

                $latestVersion = ContentPageVersion::where('page_id', $page->id)->max('version_number') ?? 0;
                $nextVersionNumber = $latestVersion + 1;

                $seoTitle = array_key_exists('seo_title', $pageMeta) ? $pageMeta['seo_title'] : $page->seo_title;
                $seoDescription = array_key_exists('seo_description', $pageMeta) ? $pageMeta['seo_description'] : $page->seo_description;

                $version = ContentPageVersion::create([
                    'page_id' => $page->id,
                    'version_number' => $nextVersionNumber,
                    'snapshot' => [
                        'page' => [
                            'id' => $page->id,
                            'slug' => $page->slug,
                            'title' => $page->title,
                            'type' => $page->type->value,
                            'seo_title' => $seoTitle,
                            'seo_description' => $seoDescription,
                        ],
                        'sections' => $remappedSections,
                        'source' => 'imported',
                        'imported_from' => $originalFilename,
                        'imported_at' => now()->toIso8601String(),
                        'imported_by' => $adminId,
                        'media_summary' => [
                            'imported' => $importedMediaCount,
                            'reused' => $reusedMediaCount,
                        ],
                        'warnings' => $warnings,
                    ],
                    'published_by' => $adminId,
                ]);

                if ($applyToDraft) {
                    $this->publisher->restoreSections($page, $remappedSections);
                    $page->update(['seo_title' => $seoTitle, 'seo_description' => $seoDescription]);
                }

                AdminActivityLogger::log('content.page_imported', $page, [
                    'version_number' => $nextVersionNumber,
                    'source_file' => $originalFilename,
                    'sections_count' => count($remappedSections),
                    'imported_images' => $importedMediaCount,
                    'reused_images' => $reusedMediaCount,
                    'applied_to_draft' => $applyToDraft,
                    'warnings' => count($warnings),
                ]);

                return new PageImportResultDto(
                    page: $page,
                    version: $version,
                    sectionsCount: count($remappedSections),
                    importedMediaCount: $importedMediaCount,
                    reusedMediaCount: $reusedMediaCount,
                    sourceFilename: $originalFilename,
                    warnings: $warnings
                );
            });
        } catch (Throwable $e) {
            // The database rolled back; take the image files written for it with it
            foreach ($storedPaths as $path) {
                Storage::disk('public')->delete($path);
            }

            throw $e;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function readManifest(ZipArchive $zip): array
    {
        $stat = $zip->statName('manifest.json');
        if ($stat === false) {
            throw new InvalidArgumentException('This is not a page export: manifest.json is missing.');
        }

        if ($stat['size'] > self::MAX_MANIFEST_BYTES) {
            throw new InvalidArgumentException('manifest.json is too large.');
        }

        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        if (! is_array($manifest) || empty($manifest['page']) || ! is_array($manifest['page'])
            || ! isset($manifest['sections']) || ! is_array($manifest['sections'])) {
            throw new InvalidArgumentException('manifest.json in this archive is damaged or not a page export.');
        }

        if ((int) ($manifest['schema_version'] ?? 1) > PageExportService::MANIFEST_SCHEMA_VERSION) {
            throw new InvalidArgumentException('This export was made by a newer version of the shop. Update this site first.');
        }

        return $manifest;
    }

    /**
     * Store the bundle's images, reusing any identical file this install already has.
     *
     * @param  array<string, mixed>  $mediaMap  From the archive's manifest, so not trusted to be well formed
     * @param  array<int, string>  $warnings
     * @param  array<int, string>  $storedPaths
     * @return array{0: array<string, int>, 1: int, 2: int}
     */
    protected function importMedia(ZipArchive $zip, array $mediaMap, array &$warnings, array &$storedPaths): array
    {
        $mapping = [];
        $imported = 0;
        $reused = 0;

        foreach ($mediaMap as $ref => $meta) {
            $meta = is_array($meta) ? $meta : [];
            $label = (string) ($meta['filename'] ?? $ref);

            $stat = $zip->statName((string) $ref);
            if ($stat === false) {
                $warnings[] = "Image {$label} is missing from the archive; the item imports without it.";

                continue;
            }

            if ($stat['size'] > self::MAX_IMAGE_BYTES) {
                $warnings[] = "Image {$label} is larger than 5 MB and was skipped.";

                continue;
            }

            $fileBytes = $zip->getFromName((string) $ref);
            $imageInfo = $fileBytes !== false ? @getimagesizefromstring($fileBytes) : false;
            $type = $imageInfo ? (self::IMAGE_TYPES[$imageInfo[2]] ?? null) : null;

            if ($fileBytes === false || ! $imageInfo || ! $type) {
                $warnings[] = "File {$label} is not a PNG, JPG or WebP image and was skipped.";

                continue;
            }

            $existing = $this->findExistingMediaByHash('public', hash('sha256', $fileBytes), strlen($fileBytes));
            if ($existing) {
                $mapping[$ref] = $existing->id;
                $reused++;

                continue;
            }

            $mapping[$ref] = $this->storeImportedMedia($fileBytes, $meta, $type, $imageInfo, $storedPaths)->id;
            $imported++;
        }

        return [$mapping, $imported, $reused];
    }

    /**
     * @param  array<string, mixed>  $pageMeta
     */
    protected function resolveTargetPage(array $pageMeta): ContentPage
    {
        $slug = Str::slug((string) ($pageMeta['slug'] ?? '')) ?: 'imported-page';

        return ContentPage::where('slug', $slug)->first() ?? ContentPage::create([
            'title' => Str::limit((string) ($pageMeta['title'] ?? 'Imported Page'), 255, ''),
            'slug' => $slug,
            'type' => PageType::tryFrom((string) ($pageMeta['type'] ?? '')) ?? PageType::Landing,
            'status' => PageStatus::Draft,
            'seo_title' => $pageMeta['seo_title'] ?? null,
            'seo_description' => $pageMeta['seo_description'] ?? null,
        ]);
    }

    /**
     * Turn manifest sections into snapshot-shaped sections with this install's media and link ids.
     *
     * @param  array<int, mixed>  $sectionsData
     * @param  array<string, int>  $mediaIdMapping
     * @param  array<int, string>  $warnings
     * @return array<int, array<string, mixed>>
     */
    protected function remapSections(array $sectionsData, array $mediaIdMapping, array &$warnings): array
    {
        $remapped = [];

        foreach ($sectionsData as $sIndex => $s) {
            $type = is_array($s) ? (string) ($s['type'] ?? '') : '';
            if (! $this->typeRegistry->has($type)) {
                $warnings[] = "Section type '{$type}' does not exist on this site and was skipped.";

                continue;
            }

            $items = [];
            foreach ($s['items'] ?? [] as $iIndex => $i) {
                $desktopRef = $i['desktop_media_ref'] ?? null;
                $mobileRef = $i['mobile_media_ref'] ?? null;
                $linkType = $i['link_type'] ?? null;

                $items[] = [
                    'position' => $i['position'] ?? $iIndex,
                    'desktop_media_id' => $desktopRef ? ($mediaIdMapping[$desktopRef] ?? null) : null,
                    'mobile_media_id' => $mobileRef ? ($mediaIdMapping[$mobileRef] ?? null) : null,
                    'link_type' => LinkType::tryFrom((string) $linkType)?->value,
                    'link_id' => $this->localLinkId($linkType, $i['link_id'] ?? null, $i['link_ref'] ?? null, $warnings),
                    'link_url' => $i['link_url'] ?? null,
                    'settings' => is_array($i['settings'] ?? null) ? $i['settings'] : [],
                ];
            }

            $remapped[] = [
                'type' => $type,
                'schema_version' => (int) ($s['schema_version'] ?? 1),
                'position' => $s['position'] ?? $sIndex,
                'visibility' => $s['visibility'] ?? 'all',
                'starts_at' => $s['starts_at'] ?? null,
                'ends_at' => $s['ends_at'] ?? null,
                'is_hidden' => (bool) ($s['is_hidden'] ?? false),
                'settings' => is_array($s['settings'] ?? null) ? $s['settings'] : [],
                'items' => $items,
            ];
        }

        return $remapped;
    }

    /**
     * Find this install's id for a link target by its portable reference.
     *
     * When nothing matches, the slug (or UPID) is kept: the link resolver accepts those too, so the link starts
     * working once the target exists here. Until then the storefront hides that item.
     *
     * @param  array<string, string>|null  $linkRef
     * @param  array<int, string>  $warnings
     */
    protected function localLinkId(?string $linkType, mixed $linkId, mixed $linkRef, array &$warnings): ?string
    {
        $type = LinkType::tryFrom((string) $linkType);
        $linkId = blank($linkId) ? null : (string) $linkId;

        if (! in_array($type, [LinkType::Category, LinkType::Brand, LinkType::Product, LinkType::Page], true)) {
            return $linkId;
        }

        // A bundle without portable refs: its ids belong to the exporting install, so they are only a guess here
        if (! is_array($linkRef) || $linkRef === []) {
            if ($linkId !== null) {
                $warnings[] = "A {$type->value} link (id {$linkId}) has no slug in this export; check it points at the right {$type->value}.";
            }

            return $linkId;
        }

        $slug = isset($linkRef['slug']) ? (string) $linkRef['slug'] : null;
        $upid = isset($linkRef['upid']) ? (string) $linkRef['upid'] : null;

        $found = match ($type) {
            LinkType::Category => $slug ? $this->catalogRead->findCategory($slug) : null,
            LinkType::Brand => $slug ? $this->catalogRead->findBrand($slug) : null,
            LinkType::Product => ($upid ? $this->catalogRead->findProduct($upid) : null)
                ?? ($slug ? $this->catalogRead->findProduct($slug) : null),
            LinkType::Page => $slug ? ContentPage::where('slug', $slug)->first(['id'])?->toArray() : null,
        };

        if ($found && isset($found['id'])) {
            return (string) $found['id'];
        }

        $key = $upid ?? $slug;
        $warnings[] = "No {$type->value} '{$key}' on this site; that link stays hidden on the storefront until it exists.";

        return $key;
    }

    /**
     * Find an existing media record by SHA-256 hash and size matching.
     */
    protected function findExistingMediaByHash(string $disk, string $sha256, int $sizeBytes): ?ContentMedia
    {
        $candidates = ContentMedia::where('disk', $disk)
            ->where('size_bytes', $sizeBytes)
            ->get();

        foreach ($candidates as $candidate) {
            if (Storage::disk($disk)->exists($candidate->path)) {
                $candidateContent = Storage::disk($disk)->get($candidate->path);
                if ($candidateContent !== null && hash('sha256', $candidateContent) === $sha256) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Store a verified image file and create its ContentMedia record. The extension comes from the image's real type.
     *
     * @param  array<string, mixed>  $meta
     * @param  array{ext: string, mime: string}  $type
     * @param  array<int|string, mixed>  $imageInfo
     * @param  array<int, string>  $storedPaths
     */
    protected function storeImportedMedia(string $fileBytes, array $meta, array $type, array $imageInfo, array &$storedPaths): ContentMedia
    {
        $disk = 'public';
        $folder = 'content-media';
        $baseName = 'media-'.Str::random(16);
        $storedPath = "{$folder}/{$baseName}.{$type['ext']}";

        if (! Storage::disk($disk)->put($storedPath, $fileBytes)) {
            throw new RuntimeException('Could not save an imported image to storage.');
        }
        $storedPaths[] = $storedPath;

        $variants = [];
        if (in_array($type['ext'], ['jpg', 'png'], true) && function_exists('imagewebp')) {
            $webpPath = "{$folder}/{$baseName}.webp";
            if ($this->convertToWebp(Storage::disk($disk)->path($storedPath), Storage::disk($disk)->path($webpPath), $type['ext'])) {
                $variants['webp'] = $webpPath;
                $storedPaths[] = $webpPath;
            }
        }

        $filename = basename(str_replace('\\', '/', (string) ($meta['filename'] ?? '')));

        return ContentMedia::create([
            'filename' => Str::limit($filename !== '' ? $filename : "{$baseName}.{$type['ext']}", 255, ''),
            'disk' => $disk,
            'path' => $storedPath,
            'variants' => $variants ?: null,
            'mime_type' => $type['mime'],
            'size_bytes' => strlen($fileBytes),
            'width' => (int) $imageInfo[0],
            'height' => (int) $imageInfo[1],
            'alt_text' => trim((string) ($meta['alt_text'] ?? '')),
        ]);
    }

    /**
     * Convert PNG or JPG image to WebP using GD.
     */
    protected function convertToWebp(string $sourcePath, string $targetPath, string $extension): bool
    {
        $image = match ($extension) {
            'png' => @imagecreatefrompng($sourcePath),
            'jpg' => @imagecreatefromjpeg($sourcePath),
            default => false,
        };

        if (! $image) {
            return false;
        }

        if ($extension === 'png') {
            imagepalettetotruecolor($image);
            imagealphablending($image, true);
            imagesavealpha($image, true);
        }

        $result = @imagewebp($image, $targetPath, 85);
        imagedestroy($image);

        return (bool) $result;
    }
}

<?php

namespace App\Content\Services;

use App\Catalog\Contracts\CatalogReadInterface;
use App\Content\Enums\LinkType;
use App\Content\Models\ContentMedia;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentPageVersion;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Packs a page (its draft, or one saved version) into a .zip that another install can import: manifest.json with the
 * sections, plus every image the sections use under media/.
 *
 * Ids differ between installs, so each linked category, brand, page or product also carries a portable "link_ref"
 * (slug, and UPID for products) that the importing install matches against its own catalogue.
 */
class PageExportService
{
    public const MANIFEST_SCHEMA_VERSION = 1;

    public function __construct(
        protected CatalogReadInterface $catalogRead
    ) {}

    /**
     * Export a page to a self-contained ZIP archive.
     *
     * @return string Path to temporary zip file
     */
    public function export(ContentPage $page, ?ContentPageVersion $version = null): string
    {
        $tempBase = tempnam(sys_get_temp_dir(), 'page_export_');
        if ($tempBase === false) {
            throw new RuntimeException('Could not create a temporary file for the export.');
        }
        @unlink($tempBase);
        $zipPath = $tempBase.'.zip';

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Failed to create ZIP archive at [{$zipPath}].");
        }

        // Both sources reduce to the snapshot shape PagePublishService::buildSnapshot() writes
        if ($version) {
            $sectionsData = $version->snapshot['sections'] ?? [];
        } else {
            $page->load(['sections.items']);
            $sectionsData = app(PagePublishService::class)->buildSnapshot($page)['sections'];
        }

        /** @var array<string, ContentMedia> $mediaList */
        $mediaList = [];
        $sections = [];

        foreach ($sectionsData as $sIndex => $s) {
            $items = [];
            foreach ($s['items'] ?? [] as $iIndex => $i) {
                $linkType = $i['link_type'] ?? null;
                $linkId = $i['link_id'] ?? null;

                $items[] = [
                    'position' => $i['position'] ?? $iIndex,
                    'link_type' => $linkType,
                    'link_id' => $linkId,
                    'link_ref' => $this->portableLinkRef($linkType, $linkId),
                    'link_url' => $i['link_url'] ?? null,
                    'settings' => $i['settings'] ?? [],
                    'desktop_media_ref' => $this->registerMedia($i['desktop_media_id'] ?? null, $mediaList),
                    'mobile_media_ref' => $this->registerMedia($i['mobile_media_id'] ?? null, $mediaList),
                ];
            }

            $sections[] = [
                'type' => $s['type'],
                'schema_version' => $s['schema_version'] ?? 1,
                'position' => $s['position'] ?? $sIndex,
                'visibility' => $s['visibility'] ?? 'all',
                'starts_at' => $s['starts_at'] ?? null,
                'ends_at' => $s['ends_at'] ?? null,
                'is_hidden' => (bool) ($s['is_hidden'] ?? false),
                'settings' => $s['settings'] ?? [],
                'items' => $items,
            ];
        }

        // Bundle the image files; a record whose file is missing is left out and the item imports without it
        $mediaMap = [];
        foreach ($mediaList as $ref => $media) {
            if (! Storage::disk($media->disk)->exists($media->path)) {
                continue;
            }

            $fileBytes = Storage::disk($media->disk)->get($media->path);
            if (! is_string($fileBytes)) {
                continue;
            }

            $zip->addFromString($ref, $fileBytes);

            $mediaMap[$ref] = [
                'sha256' => hash('sha256', $fileBytes),
                'filename' => $media->filename,
                'mime_type' => $media->mime_type,
                'width' => $media->width,
                'height' => $media->height,
                'alt_text' => $media->alt_text,
                'size_bytes' => strlen($fileBytes),
            ];
        }

        $snapshotPage = $version?->snapshot['page'] ?? [];

        $manifest = [
            'schema_version' => self::MANIFEST_SCHEMA_VERSION,
            'exported_at' => now()->toIso8601String(),
            'exported_from' => config('app.url'),
            'exported_version' => $version?->version_number,
            'page' => [
                'title' => $page->title,
                'slug' => $page->slug,
                'type' => $page->type->value,
                'seo_title' => array_key_exists('seo_title', $snapshotPage) ? $snapshotPage['seo_title'] : $page->seo_title,
                'seo_description' => array_key_exists('seo_description', $snapshotPage) ? $snapshotPage['seo_description'] : $page->seo_description,
            ],
            'sections' => $sections,
            'media_map' => $mediaMap,
        ];

        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->close();

        return $zipPath;
    }

    /**
     * Generate a standard filename for an exported page archive.
     */
    public function generateFilename(ContentPage $page, ?ContentPageVersion $version = null): string
    {
        $date = now()->format('Y-m-d-His');
        $suffix = $version ? "-v{$version->version_number}" : '';

        return "page-{$page->slug}{$suffix}-{$date}.zip";
    }

    /**
     * The install-independent identity of a link target, or null when the link needs none (search, URL, no link).
     *
     * @return array{slug?: string, upid?: string}|null
     */
    protected function portableLinkRef(?string $linkType, ?string $linkId): ?array
    {
        if (blank($linkId)) {
            return null;
        }

        $target = match (LinkType::tryFrom((string) $linkType)) {
            LinkType::Category => $this->catalogRead->findCategory($linkId),
            LinkType::Brand => $this->catalogRead->findBrand($linkId),
            LinkType::Product => $this->catalogRead->findProduct($linkId),
            LinkType::Page => ContentPage::where('id', $linkId)->orWhere('slug', $linkId)->first(['slug'])?->toArray(),
            default => null,
        };

        if (! $target) {
            return null;
        }

        return array_filter([
            'slug' => $target['slug'] ?? null,
            'upid' => $target['upid'] ?? null,
        ]);
    }

    /**
     * Register a media record into the export list and return its archive path.
     *
     * @param  array<string, ContentMedia>  $mediaList
     */
    protected function registerMedia(mixed $mediaId, array &$mediaList): ?string
    {
        if (! is_numeric($mediaId) || ! ($media = ContentMedia::whereKey((int) $mediaId)->first())) {
            return null;
        }

        $ext = strtolower(pathinfo($media->path, PATHINFO_EXTENSION) ?: 'webp');
        $ref = "media/media_{$media->id}.{$ext}";
        $mediaList[$ref] ??= $media;

        return $ref;
    }
}

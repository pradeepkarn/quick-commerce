<?php

namespace App\Content\Services;

use App\Content\Models\ContentMedia;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Smaller WebP copies of banner and tile images ("media-x.jpg" -> "media-x-480.webp"), so a phone showing a tile
 * at 180 px does not download the full 1080 px upload. Recorded on the media as variants['webp_widths'].
 */
class ContentMediaResizer
{
    /**
     * Tiles on phones, tiles on desktop and phone banners, then desktop banners.
     */
    public const WIDTHS = [480, 800, 1200];

    public const QUALITY = 80;

    /**
     * Larger images are skipped rather than risk running out of memory (about 40 MP).
     */
    protected const MAX_PIXELS = 40_000_000;

    /**
     * Write the copies smaller than the original and record them. Returns the widths written.
     *
     * @return list<int>
     */
    public function resize(ContentMedia $media): array
    {
        $disk = Storage::disk($media->disk);
        if (! $disk->exists($media->path)) {
            return $this->record($media, []);
        }

        $sourcePath = $disk->path($media->path);
        $info = @getimagesize($sourcePath);
        if ($info === false || $info[0] * $info[1] > self::MAX_PIXELS) {
            return $this->record($media, []);
        }

        $widths = array_values(array_filter(self::WIDTHS, fn (int $w) => $w < $info[0]));
        if ($widths === []) {
            return $this->record($media, []);
        }

        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($sourcePath),
            default => false,
        };
        if (! $source instanceof GdImage) {
            return $this->record($media, []);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $written = [];

        foreach ($widths as $targetWidth) {
            $targetHeight = max(1, (int) round($height * $targetWidth / $width));
            $resized = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

            ob_start();
            $ok = imagewebp($resized, null, self::QUALITY);
            $bytes = (string) ob_get_clean();
            imagedestroy($resized);

            if ($ok && $bytes !== '') {
                $disk->put(self::resizedPath($media->path, $targetWidth), $bytes);
                $written[] = $targetWidth;
            }
        }

        imagedestroy($source);

        return $this->record($media, $written);
    }

    /**
     * Delete the copies, e.g. when the media is deleted.
     */
    public function deleteResized(ContentMedia $media): void
    {
        $paths = array_map(fn (int $w) => self::resizedPath($media->path, $w), self::widthsOf($media));

        if ($paths !== []) {
            Storage::disk($media->disk)->delete($paths);
        }
    }

    /**
     * @return list<int>
     */
    public static function widthsOf(ContentMedia $media): array
    {
        $widths = $media->variants['webp_widths'] ?? [];

        return is_array($widths) ? array_values(array_map('intval', $widths)) : [];
    }

    public static function resizedPath(string $originalPath, int $width): string
    {
        $info = pathinfo($originalPath);
        $directory = ($info['dirname'] ?? '.') === '.' ? '' : $info['dirname'].'/';

        return "{$directory}{$info['filename']}-{$width}.webp";
    }

    /**
     * @param  list<int>  $widths
     * @return list<int>
     */
    protected function record(ContentMedia $media, array $widths): array
    {
        $variants = $media->variants ?? [];
        $variants['webp_widths'] = $widths;
        $media->forceFill(['variants' => $variants])->saveQuietly();

        return $widths;
    }
}

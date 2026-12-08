<?php

namespace App\Services;

use App\Models\ListingPhoto;
use App\Models\ProductImage;
use GdImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Writes WebP copies of a product photo (or a store's own listing photo) at standard widths beside the original ("photo.jpg" ->
 * "photo-640.webp"), so pages can serve a size that fits instead of the seller's full upload.
 * The original is kept untouched for the sitemap, schema and zoom.
 */
class ProductImageResizer
{
    /**
     * Search thumbnails and cart rows, catalog cards, then the product page on phones and desktop.
     */
    public const WIDTHS = [320, 640, 960, 1280];

    public const QUALITY = 80;

    /**
     * Photos above this many pixels are skipped rather than risk running out of memory (about 40 MP).
     */
    protected const MAX_PIXELS = 40_000_000;

    /**
     * Generate the resized copies and record them on the image. Returns the widths written.
     *
     * @return list<int>
     */
    public function resize(ProductImage|ListingPhoto $image): array
    {
        $disk = Storage::disk('public');
        $extension = strtolower(pathinfo($image->path, PATHINFO_EXTENSION));

        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) || ! $disk->exists($image->path)) {
            return $this->record($image, [], null, null);
        }

        $sourcePath = $disk->path($image->path);
        $info = @getimagesize($sourcePath);

        if ($info === false || $info[0] * $info[1] > self::MAX_PIXELS) {
            Log::warning('Product image not resized: unreadable or too large', ['image' => $image::class, 'id' => $image->id, 'path' => $image->path]);

            return $this->record($image, [], null, null);
        }

        $this->raiseMemoryLimitFor($info[0], $info[1]);

        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($sourcePath),
            default => false,
        };

        if (! $source instanceof GdImage) {
            return $this->record($image, [], null, null);
        }

        if ($info[2] === IMAGETYPE_JPEG) {
            $source = $this->applyExifOrientation($source, $sourcePath);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $widths = self::widthsFor($width);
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
                $disk->put(self::resizedPath($image->path, $targetWidth), $bytes);
                $written[] = $targetWidth;
            }
        }

        imagedestroy($source);

        return $this->record($image, $written, $width, $height);
    }

    /**
     * Delete every resized copy of an image, e.g. when the image is removed.
     */
    public function deleteResized(ProductImage|ListingPhoto $image): void
    {
        $paths = array_map(fn (int $w) => self::resizedPath($image->path, $w), $image->resized_widths ?? []);

        if ($paths !== []) {
            Storage::disk('public')->delete($paths);
        }
    }

    /**
     * Standard widths below the original's, plus the original width itself when it is under the largest,
     * so the browser always has a full-resolution WebP and nothing is ever upscaled.
     *
     * @return list<int<1, max>>
     */
    public static function widthsFor(int $originalWidth): array
    {
        $widths = array_values(array_filter(self::WIDTHS, fn (int $w) => $w < $originalWidth));

        if ($originalWidth >= 1 && $originalWidth <= max(self::WIDTHS)) {
            $widths[] = $originalWidth;
        }

        return $widths;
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
    protected function record(ProductImage|ListingPhoto $image, array $widths, ?int $width, ?int $height): array
    {
        // Store photos keep only the widths; product photos also record their size for the page layout
        $image->forceFill($image instanceof ProductImage
            ? ['resized_widths' => $widths, 'width' => $width, 'height' => $height]
            : ['resized_widths' => $widths])->saveQuietly();

        return $widths;
    }

    /**
     * GD holds about 5 bytes per pixel for the source; give a large phone photo room without a global change.
     */
    protected function raiseMemoryLimitFor(int $width, int $height): void
    {
        $needed = (int) ($width * $height * 5 * 1.5) + 64 * 1024 * 1024;
        $current = $this->bytes((string) ini_get('memory_limit'));

        if ($current !== -1 && $current < $needed) {
            ini_set('memory_limit', (string) min($needed, 512 * 1024 * 1024));
        }
    }

    protected function bytes(string $value): int
    {
        if ($value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Phone cameras save photos sideways and record the rotation in EXIF. Browsers honour it for the original,
     * but the WebP copies carry no EXIF, so the pixels are turned upright here.
     */
    protected function applyExifOrientation(GdImage $image, string $path): GdImage
    {
        $orientation = $this->exifOrientation($path);

        // A rotation GD cannot do leaves the photo as it was
        $rotated = match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        } ?: $image;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($rotated, IMG_FLIP_HORIZONTAL);
        }

        if ($rotated !== $image) {
            imagedestroy($image);
        }

        return $rotated;
    }

    /**
     * The EXIF orientation tag (1-8), read with ext-exif when installed and otherwise from the JPEG's APP1 segment.
     */
    protected function exifOrientation(string $path): int
    {
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);

            return (int) ($exif['Orientation'] ?? 1);
        }

        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return 1;
        }

        try {
            if (fread($handle, 2) !== "\xFF\xD8") {
                return 1;
            }

            // Walk the JPEG markers up to the image data looking for the Exif APP1 segment
            while (! feof($handle)) {
                $marker = fread($handle, 2);
                if ($marker === false || strlen($marker) < 2 || $marker[0] !== "\xFF" || $marker === "\xFF\xDA") {
                    return 1;
                }

                $lengthBytes = fread($handle, 2);
                $unpacked = $lengthBytes !== false && strlen($lengthBytes) === 2 ? unpack('n', $lengthBytes) : false;
                $length = $unpacked !== false ? (int) $unpacked[1] : 0;
                if ($length < 2) {
                    return 1;
                }

                $segment = $length > 2 ? (string) fread($handle, $length - 2) : '';
                if ($marker === "\xFF\xE1" && str_starts_with($segment, "Exif\0\0")) {
                    return $this->orientationFromTiff(substr($segment, 6));
                }
            }
        } finally {
            fclose($handle);
        }

        return 1;
    }

    protected function orientationFromTiff(string $tiff): int
    {
        $little = str_starts_with($tiff, 'II');
        if (! $little && ! str_starts_with($tiff, 'MM')) {
            return 1;
        }

        $short = fn (int $offset) => unpack($little ? 'v' : 'n', substr($tiff, $offset, 2))[1] ?? 0;
        $long = fn (int $offset) => unpack($little ? 'V' : 'N', substr($tiff, $offset, 4))[1] ?? 0;

        $ifd = $long(4);
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }

        $entries = $short($ifd);
        for ($i = 0; $i < $entries; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > strlen($tiff)) {
                break;
            }

            if ($short($entry) === 0x0112) {
                $value = $short($entry + 8);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }
}

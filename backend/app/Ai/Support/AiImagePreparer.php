<?php

namespace App\Ai\Support;

use App\Ai\Data\AiImage;
use GdImage;

/**
 * Shrinks a photo to a small JPEG for an AI request. The stored photo is never changed.
 */
class AiImagePreparer
{
    public function __construct(
        protected int $maxPixels = 1024,
    ) {}

    /**
     * A shrunk copy of the photo at this path, or null when it cannot be read as a photo.
     */
    public function fromPath(string $path): ?AiImage
    {
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40_000_000) {
            return null;
        }

        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => false,
        };
        if (! $source instanceof GdImage) {
            return null;
        }

        [$width, $height] = [imagesx($source), imagesy($source)];
        $scale = min(1, $this->maxPixels / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        // White behind transparent PNGs, since JPEG has no transparency
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 82);
        $jpeg = (string) ob_get_clean();

        return $jpeg === '' ? null : new AiImage(base64_encode($jpeg));
    }
}

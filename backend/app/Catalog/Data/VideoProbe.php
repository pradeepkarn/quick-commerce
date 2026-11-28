<?php

namespace App\Catalog\Data;

/**
 * What ffprobe found in a video file.
 */
final readonly class VideoProbe
{
    public function __construct(
        public int $durationMs,
        public int $width,
        public int $height,
    ) {}
}

<?php

namespace App\Catalog\Contracts;

use App\Catalog\Data\VideoProbe;
use App\Catalog\Support\VideoProcessingException;

/**
 * Turns an uploaded video into something every browser plays. The real one runs ffmpeg; tests use a fake.
 */
interface VideoTranscoder
{
    public function isAvailable(): bool;

    /**
     * Length and picture size of a video file.
     *
     * @throws VideoProcessingException when the file is not a readable video
     */
    public function probe(string $inputPath): VideoProbe;

    /**
     * Write an H.264/AAC MP4 no taller than $maxHeight, cut at $maxSeconds, ready to start playing while loading.
     *
     * @throws VideoProcessingException
     */
    public function transcode(string $inputPath, string $outputPath, int $maxHeight, int $maxSeconds): void;

    /**
     * Write a JPEG picture from about one second in (or the first frame of a shorter video).
     *
     * @throws VideoProcessingException
     */
    public function poster(string $inputPath, string $outputPath, int $maxHeight): void;
}

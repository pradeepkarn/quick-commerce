<?php

namespace App\Catalog\Support;

use App\Catalog\Contracts\VideoTranscoder;
use App\Catalog\Data\VideoProbe;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Runs ffprobe and ffmpeg (paths in config catalog.videos). Arguments are passed as a list, never through a shell.
 */
class FfmpegVideoTranscoder implements VideoTranscoder
{
    public function isAvailable(): bool
    {
        try {
            return Process::timeout(10)->run([$this->ffmpeg(), '-version'])->successful()
                && Process::timeout(10)->run([$this->ffprobe(), '-version'])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    public function probe(string $inputPath): VideoProbe
    {
        $result = Process::timeout(60)->run([
            $this->ffprobe(), '-v', 'error',
            '-select_streams', 'v:0',
            '-show_entries', 'stream=width,height:format=duration',
            '-of', 'json',
            $inputPath,
        ]);

        $data = $result->successful() ? json_decode($result->output(), true) : null;
        $stream = is_array($data) ? ($data['streams'][0] ?? null) : null;
        $duration = is_array($data) ? (float) ($data['format']['duration'] ?? 0) : 0.0;

        if (! is_array($stream) || empty($stream['width']) || empty($stream['height']) || $duration <= 0) {
            $this->logFailure('probe', $result->errorOutput());

            throw new VideoProcessingException('This file could not be read as a video. Record or export it again as MP4 and upload that.');
        }

        return new VideoProbe((int) round($duration * 1000), (int) $stream['width'], (int) $stream['height']);
    }

    public function transcode(string $inputPath, string $outputPath, int $maxHeight, int $maxSeconds): void
    {
        $result = Process::timeout(600)->run([
            $this->ffmpeg(), '-y', '-v', 'error',
            '-i', $inputPath,
            '-t', (string) $maxSeconds,
            // Never taller than $maxHeight, never enlarged, even sizes as H.264 needs
            '-vf', "scale=-2:'trunc(min({$maxHeight},ih)/2)*2'",
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26', '-profile:v', 'high', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '96k', '-ac', '2',
            '-movflags', '+faststart',
            $outputPath,
        ]);

        if (! $result->successful() || ! is_file($outputPath) || filesize($outputPath) === 0) {
            $this->logFailure('transcode', $result->errorOutput());

            throw new VideoProcessingException('The video could not be converted. Try a different file, for example one exported as MP4.');
        }
    }

    public function poster(string $inputPath, string $outputPath, int $maxHeight): void
    {
        foreach (['1', '0'] as $at) {
            $result = Process::timeout(120)->run([
                $this->ffmpeg(), '-y', '-v', 'error',
                '-ss', $at, '-i', $inputPath,
                '-frames:v', '1',
                '-vf', "scale=-2:'min({$maxHeight},ih)'",
                '-q:v', '3',
                $outputPath,
            ]);

            if ($result->successful() && is_file($outputPath) && filesize($outputPath) > 0) {
                return;
            }
        }

        $this->logFailure('poster', $result->errorOutput());

        throw new VideoProcessingException('A preview picture could not be taken from the video. Try a different file.');
    }

    protected function ffmpeg(): string
    {
        return (string) config('catalog.videos.ffmpeg', 'ffmpeg');
    }

    protected function ffprobe(): string
    {
        return (string) config('catalog.videos.ffprobe', 'ffprobe');
    }

    protected function logFailure(string $step, string $output): void
    {
        Log::warning("Product video {$step} failed", ['ffmpeg' => mb_substr($output, 0, 2000)]);
    }
}

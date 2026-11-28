<?php

// Shared fakes and helpers for product video tests (docs/prompts/product-videos.md).

use App\Catalog\Contracts\VideoTranscoder;
use App\Catalog\Data\VideoProbe;
use App\Catalog\Support\VideoProcessingException;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * Stands in for ffmpeg: writes small files and reports whatever length the test sets.
 */
class FakeVideoTranscoder implements VideoTranscoder
{
    public bool $available = true;

    public int $durationMs = 12_000;

    public bool $unreadable = false;

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function probe(string $inputPath): VideoProbe
    {
        if ($this->unreadable) {
            throw new VideoProcessingException('This file could not be read as a video.');
        }

        return new VideoProbe($this->durationMs, 1280, 720);
    }

    public function transcode(string $inputPath, string $outputPath, int $maxHeight, int $maxSeconds): void
    {
        file_put_contents($outputPath, str_repeat('v', 2048));
    }

    public function poster(string $inputPath, string $outputPath, int $maxHeight): void
    {
        file_put_contents($outputPath, 'jpg');
    }
}

/**
 * An approved product created by a fresh seller.
 *
 * @return array{0: User, 1: Product}
 */
function videoSellerProduct(): array
{
    $product = makeSearchableProduct(['title' => 'Dino Night Lamp']);
    $user = User::factory()->create();
    $seller = SellerProfile::factory()->create(['user_id' => $user->id, 'status' => 'approved']);
    $product->update(['created_by' => $seller->id]);

    return [$user, $product->fresh()];
}

function videoFile(string $name = 'clip.mp4', int $kb = 2048, string $mime = 'video/mp4'): UploadedFile
{
    return UploadedFile::fake()->create($name, $kb, $mime);
}

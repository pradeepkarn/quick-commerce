<?php

namespace App\Catalog\Services;

use App\Catalog\Contracts\VideoTranscoder;
use App\Catalog\Enums\ProductVideoReview;
use App\Catalog\Enums\ProductVideoStatus;
use App\Catalog\Jobs\ProcessProductVideoJob;
use App\Catalog\Models\ProductVideo;
use App\Catalog\Support\VideoProcessingException;
use App\Models\Admin;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Product videos (docs/prompts/product-videos.md): keep the upload, convert it in the background, have admin review
 * it, replace or remove. An approved video stays on the product page until a newer one is approved.
 */
class ProductVideoService
{
    public function __construct(
        protected VideoTranscoder $transcoder,
    ) {}

    /**
     * The seller's latest video for a product, whatever its state.
     */
    public function current(Product $product): ?ProductVideo
    {
        return ProductVideo::where('product_id', $product->id)->latest('id')->first();
    }

    /**
     * The video customers see: the newest converted, approved one.
     */
    public function shown(Product $product): ?ProductVideo
    {
        return ProductVideo::where('product_id', $product->id)->shown()->latest('id')->first();
    }

    /**
     * Approve a video: customers see it, and the product's other videos (an older approved one) are removed.
     */
    public function approve(ProductVideo $video, ?Admin $admin): void
    {
        if (! $video->isReady()) {
            throw new VideoProcessingException('Only a processed video can be approved.');
        }

        DB::transaction(function () use ($video, $admin) {
            $video->update([
                'review_status' => ProductVideoReview::Approved,
                'review_reason' => null,
                'reviewed_at' => now(),
                'reviewed_by_admin_id' => $admin?->id,
            ]);

            ProductVideo::where('product_id', $video->product_id)->whereKeyNot($video->id)->get()->each->delete();
        });
    }

    /**
     * Reject a video with a reason the seller reads. An older approved video, if any, keeps showing.
     */
    public function reject(ProductVideo $video, ?Admin $admin, string $reason): void
    {
        $video->update([
            'review_status' => ProductVideoReview::Rejected,
            'review_reason' => trim($reason),
            'reviewed_at' => now(),
            'reviewed_by_admin_id' => $admin?->id,
        ]);
    }

    /**
     * Keep an upload and queue it for converting and review. It replaces the product's other unapproved video; an
     * approved one keeps showing until this one is approved (ProductVideoService::approve()).
     * The file must already have passed ProductVideo::uploadRules().
     */
    public function store(Product $product, UploadedFile $file, ?SellerProfile $seller = null): ProductVideo
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'mp4');
        $original = $file->storeAs('product-video-uploads', Str::ulid().'.'.$extension, 'local');

        if ($original === false) {
            throw new VideoProcessingException('The video could not be saved. Try again.');
        }

        $video = DB::transaction(function () use ($product, $seller, $original) {
            ProductVideo::where('product_id', $product->id)
                ->where('review_status', '!=', ProductVideoReview::Approved)
                ->get()->each->delete();

            return ProductVideo::create([
                'product_id' => $product->id,
                'seller_profile_id' => $seller?->id,
                'status' => ProductVideoStatus::Processing,
                'review_status' => ProductVideoReview::Pending,
                'original_path' => $original,
            ]);
        });

        ProcessProductVideoJob::dispatch($video->id)
            ->onConnection(config('catalog.videos.queue_connection') ?: null)
            ->afterCommit();

        return $video;
    }

    /**
     * Convert a waiting upload. Any failure leaves the video as failed with a reason, and the original deleted.
     */
    public function process(ProductVideo $video): void
    {
        if ($video->status !== ProductVideoStatus::Processing || ! $video->original_path) {
            return;
        }

        $local = Storage::disk('local');
        $input = $local->path($video->original_path);
        $workDir = 'product-video-work/'.Str::ulid();
        $local->makeDirectory($workDir);
        $mp4 = $local->path($workDir.'/video.mp4');
        $jpg = $local->path($workDir.'/poster.jpg');

        try {
            if (! $this->transcoder->isAvailable()) {
                throw new VideoProcessingException('Video processing is not set up on this server yet. Your video was not saved; try again later.');
            }

            $maxSeconds = (int) config('catalog.videos.max_seconds', 60);
            $maxHeight = (int) config('catalog.videos.max_height', 720);

            $probe = $this->transcoder->probe($input);
            // Half a second of slack for how phones round the length
            if ($probe->durationMs > ($maxSeconds * 1000) + 500) {
                throw new VideoProcessingException('The video is '.round($probe->durationMs / 1000)." seconds long. Keep it to {$maxSeconds} seconds or less.");
            }

            $this->transcoder->transcode($input, $mp4, $maxHeight, $maxSeconds);
            $this->transcoder->poster($mp4, $jpg, $maxHeight);
            $result = $this->transcoder->probe($mp4);

            $disk = Storage::disk(ProductVideo::disk());
            $folder = 'product-videos/'.$video->product_id;
            $name = (string) Str::ulid();
            $path = $disk->putFileAs($folder, new File($mp4), $name.'.mp4');
            $poster = $disk->putFileAs($folder, new File($jpg), $name.'.jpg');

            // Replaced or removed while it was converting: keep nothing
            if (! ProductVideo::whereKey($video->id)->exists()) {
                $disk->delete(array_filter([$path, $poster]));

                return;
            }

            $video->update([
                'status' => ProductVideoStatus::Ready,
                'path' => $path ?: null,
                'poster_path' => $poster ?: null,
                'duration_ms' => $result->durationMs,
                'width' => $result->width,
                'height' => $result->height,
                'size_bytes' => (int) filesize($mp4),
                'error' => null,
                'processed_at' => now(),
            ]);
        } catch (VideoProcessingException $e) {
            $video->update(['status' => ProductVideoStatus::Failed, 'error' => $e->getMessage(), 'processed_at' => now()]);
        } catch (Throwable $e) {
            Log::error('Product video processing failed', ['product_video_id' => $video->id, 'error' => $e->getMessage()]);
            $video->update(['status' => ProductVideoStatus::Failed, 'error' => 'The video could not be processed. Try again, or try a different file.', 'processed_at' => now()]);
        } finally {
            $local->deleteDirectory($workDir);
            $local->delete($video->original_path);
            $video->forceFill(['original_path' => null])->save();
        }
    }

    public function delete(ProductVideo $video): void
    {
        $video->delete();
    }
}

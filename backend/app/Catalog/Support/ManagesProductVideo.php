<?php

namespace App\Catalog\Support;

use App\Catalog\Models\ProductVideo;
use App\Catalog\Services\ProductVideoService;
use App\Models\Product;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The seller's product video field (docs/prompts/product-videos.md), for Livewire pages that use WithFileUploads.
 * The page says which product the video belongs to, and returns null when this seller may not change it.
 */
trait ManagesProductVideo
{
    public mixed $videoUpload = null;

    abstract protected function videoProduct(): ?Product;

    /**
     * Saved as soon as it arrives, so a large file is not uploaded twice; converting happens in the background.
     */
    public function updatedVideoUpload(ProductVideoService $videos): void
    {
        try {
            $this->validate(
                ['videoUpload' => ['required', ...ProductVideo::uploadRules()]],
                collect(ProductVideo::uploadMessages())->mapWithKeys(fn ($message, $rule) => ["videoUpload.{$rule}" => $message])->all(),
            );
        } catch (ValidationException $e) {
            $this->videoUpload = null;

            throw $e;
        }

        $product = $this->videoProduct();
        if (! $product) {
            $this->videoUpload = null;
            $this->addError('videoUpload', 'Only the seller who created this product can change its video.');

            return;
        }

        try {
            $videos->store($product, $this->videoUpload, auth()->user()?->sellerProfile);
        } catch (VideoProcessingException $e) {
            $this->addError('videoUpload', $e->getMessage());
        }

        $this->videoUpload = null;
        unset($this->productVideo, $this->liveProductVideo);
    }

    public function removeVideo(ProductVideoService $videos): void
    {
        $product = $this->videoProduct();
        $video = $product ? $videos->current($product) : null;

        if ($video) {
            $videos->delete($video);
        }

        unset($this->productVideo, $this->liveProductVideo);
    }

    #[Computed]
    public function productVideo(): ?ProductVideo
    {
        $product = $this->videoProduct();

        return $product ? app(ProductVideoService::class)->current($product) : null;
    }

    /**
     * The approved video customers still see while a newer one waits for review (null when it is the same one).
     */
    #[Computed]
    public function liveProductVideo(): ?ProductVideo
    {
        $product = $this->videoProduct();
        $shown = $product ? app(ProductVideoService::class)->shown($product) : null;

        return $shown && $shown->id !== $this->productVideo?->id ? $shown : null;
    }
}

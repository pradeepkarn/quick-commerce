<?php

namespace App\SEO\Support;

use App\Content\Models\ContentMedia;
use App\Content\Services\MediaUploadService;
use App\Support\AdminPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Share image picking for the Livewire SEO screens, behind <x-admin.seo-image-field>: choose from the content
 * media library or upload into it (same rules as every content image).
 */
trait PicksShareImage
{
    use WithFileUploads;

    public ?int $imageMediaId = null;

    /** @var TemporaryUploadedFile|null */
    public $imageUpload = null;

    /**
     * Alt text for an uploaded image (the media library requires one).
     */
    abstract protected function shareImageAltText(): string;

    public function chooseImage(int $mediaId): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);

        if (ContentMedia::whereKey($mediaId)->exists()) {
            $this->imageMediaId = $mediaId;
        }
    }

    public function clearImage(): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $this->imageMediaId = null;
    }

    public function updatedImageUpload(): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $this->validate(['imageUpload' => ['image', 'max:5120']]);

        try {
            $media = app(MediaUploadService::class)->upload($this->imageUpload, $this->shareImageAltText());
            $this->imageMediaId = $media->id;
        } catch (ValidationException $e) {
            $this->addError('imageUpload', collect($e->errors())->flatten()->first() ?? 'The image could not be uploaded.');
        } finally {
            $this->imageUpload = null;
        }
    }

    #[Computed]
    public function chosenImage(): ?ContentMedia
    {
        return $this->imageMediaId ? ContentMedia::find($this->imageMediaId) : null;
    }

    /**
     * @return Collection<int, ContentMedia>
     */
    #[Computed]
    public function imageLibrary(): Collection
    {
        return ContentMedia::latest('id')->limit(24)->get();
    }
}

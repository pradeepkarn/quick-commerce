<?php

namespace App\Content\Services;

use App\Catalog\Contracts\CatalogReadInterface;
use App\Catalog\Contracts\HomeBannerSourceInterface;
use App\Content\Enums\AppBannerLinkType;
use App\Content\Models\AppBanner;
use App\Content\Models\ContentMedia;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Customer app home banners: admin changes, and the live list the home screen shows. */
class AppBannerService implements HomeBannerSourceInterface
{
    public function __construct(private readonly CatalogReadInterface $catalog) {}

    /** Collections the app can open (CatalogQueryService::collection()). */
    public const COLLECTIONS = ['new-arrivals' => 'New arrivals'];

    /** Recommended shape: 20:9, e.g. 1200 x 540. */
    public const RECOMMENDED_WIDTH = 1200;

    public const RECOMMENDED_HEIGHT = 540;

    /**
     * Live banners in carousel order (link checks against the shopper's store happen in the home builder).
     *
     * @return Collection<int, AppBanner>
     */
    public function live(): Collection
    {
        return AppBanner::query()->live()->with('media')
            ->orderBy('sort_order')->orderBy('id')
            ->get();
    }

    public function liveBanners(): array
    {
        return array_values($this->live()->map(fn (AppBanner $banner) => [
            'image' => $this->image($banner),
            'linkType' => $banner->link_type->value,
            'linkValue' => $banner->link_value,
        ])->all());
    }

    /**
     * Create or update a banner. Dates are read in the display timezone (IST) and stored in UTC.
     *
     * @param  array{content_media_id: int, alt_text: string, link_type: string, link_value: string, starts_at: ?string, ends_at: ?string, is_active: bool}  $data
     *
     * @throws ValidationException
     */
    public function save(array $data, ?AppBanner $banner = null, ?int $adminId = null): AppBanner
    {
        $type = AppBannerLinkType::tryFrom($data['link_type']);
        if ($type === null) {
            throw ValidationException::withMessages(['link_type' => 'Pick where the banner goes.']);
        }
        $value = $this->checkLink($type, trim($data['link_value']));

        if (! ContentMedia::query()->whereKey($data['content_media_id'])->exists()) {
            throw ValidationException::withMessages(['upload' => 'Upload an image for the banner.']);
        }

        $startsAt = $this->parseLocal($data['starts_at'], 'starts_at');
        $endsAt = $this->parseLocal($data['ends_at'], 'ends_at');
        if ($startsAt !== null && $endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'The end must be after the start.']);
        }

        $attributes = [
            'content_media_id' => $data['content_media_id'],
            'alt_text' => trim($data['alt_text']),
            'link_type' => $type,
            'link_value' => $value,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'is_active' => $data['is_active'],
            'updated_by_admin_id' => $adminId,
        ];

        if ($banner === null) {
            $attributes['sort_order'] = (int) (AppBanner::query()->max('sort_order') ?? 0) + 1;

            return AppBanner::query()->create($attributes);
        }

        $banner->update($attributes);

        return $banner;
    }

    /** Swap a banner with its neighbour; $direction is -1 (up) or 1 (down). */
    public function move(AppBanner $banner, int $direction): void
    {
        DB::transaction(function () use ($banner, $direction): void {
            $ordered = AppBanner::query()->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get()->values();
            $index = $ordered->search(fn (AppBanner $b) => $b->id === $banner->id);
            if ($index === false) {
                return;
            }
            $target = $index + ($direction < 0 ? -1 : 1);
            if ($target < 0 || $target >= $ordered->count()) {
                return;
            }

            $list = $ordered->all();
            [$list[$index], $list[$target]] = [$list[$target], $list[$index]];
            foreach (array_values($list) as $position => $item) {
                if ($item->sort_order !== $position + 1) {
                    $item->update(['sort_order' => $position + 1]);
                }
            }
        });
    }

    /**
     * The image for the app: a phone-sized WebP copy where one exists, and a small copy as the thumbnail.
     *
     * @return array{url: string, thumbUrl: string, alt: string, width?: int, height?: int}
     */
    public function image(AppBanner $banner): array
    {
        $media = $banner->media;
        $disk = Storage::disk($media->disk);
        $widths = ContentMediaResizer::widthsOf($media);
        $full = $media->webpUrl() ?? $media->url();

        $pick = fn (int $min): ?string => ($w = collect($widths)->sort()->first(fn (int $w) => $w >= $min)) !== null
            ? $disk->url(ContentMediaResizer::resizedPath($media->path, $w))
            : null;

        $image = [
            'url' => $pick(1200) ?? $full,
            'thumbUrl' => $pick(480) ?? $full,
            'alt' => $banner->alt_text,
        ];
        if ($media->width > 0 && $media->height > 0) {
            $image['width'] = $media->width;
            $image['height'] = $media->height;
        }

        return $image;
    }

    /** How far the image is from the recommended 20:9 shape, as a message, or null when close enough. */
    public function shapeWarning(int $width, int $height): ?string
    {
        if ($width < 1 || $height < 1) {
            return null;
        }
        $ratio = $width / $height;
        $target = self::RECOMMENDED_WIDTH / self::RECOMMENDED_HEIGHT;
        if (abs($ratio - $target) / $target <= 0.15 && $width >= 800) {
            return null;
        }

        return sprintf(
            'This image is %d x %d. Banners look best at %d x %d (a wide 20:9 shape); other shapes are cropped.',
            $width,
            $height,
            self::RECOMMENDED_WIDTH,
            self::RECOMMENDED_HEIGHT,
        );
    }

    /** @throws ValidationException */
    private function checkLink(AppBannerLinkType $type, string $value): string
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['link_value' => $message]);

        if ($value === '') {
            $fail('Say where the banner goes.');
        }

        switch ($type) {
            case AppBannerLinkType::Category:
                if (! ($this->catalog->findCategory((int) $value)['is_active'] ?? false)) {
                    $fail('Pick an active category.');
                }
                break;
            case AppBannerLinkType::Product:
                if (! ctype_digit($value) || $this->catalog->findProduct((int) $value) === null) {
                    $fail('Pick a product.');
                }
                break;
            case AppBannerLinkType::Collection:
                if (! array_key_exists($value, self::COLLECTIONS)) {
                    $fail('Pick a collection.');
                }
                break;
            case AppBannerLinkType::Search:
                if (mb_strlen($value) > 60) {
                    $fail('Keep the search words under 60 characters.');
                }
                break;
            case AppBannerLinkType::Url:
                if (! filter_var($value, FILTER_VALIDATE_URL) || ! str_starts_with(strtolower($value), 'https://')) {
                    $fail('Use a full web link starting with https://');
                }
                break;
        }

        return $value;
    }

    /** @throws ValidationException */
    private function parseLocal(?string $value, string $field): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, (string) config('app.display_timezone', 'Asia/Kolkata'))->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'Enter a valid date and time.']);
        }
    }
}

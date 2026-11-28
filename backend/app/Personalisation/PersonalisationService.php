<?php

namespace App\Personalisation;

use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Made-to-order products (names on a lamp, a couple photo, a date). The product lists the details it needs in
 * products.personalisation; the customer's answers travel on the cart line and the checkout intent to the order item,
 * where the seller reads them. Photos stay on the private disk and are shown through short-lived signed links.
 *
 * A product's fields: [{key, label, type: text|date|photo, required?, max?, help?}, ...]
 * A customer's answers: {fields: [{key, label, type, value}]} where a photo's value is its path on the private disk.
 */
class PersonalisationService
{
    public const DISK = 'local';

    public const FOLDER = 'personalisation';

    public const PHOTO_MAX_KB = 8192;

    public const TEXT_MAX = PersonalisationRules::TEXT_MAX;

    public function __construct(protected PersonalisationRules $rules) {}

    /**
     * The details a product asks for, or [] for a product sold as it is. Entries without a key, label or known type
     * are left out (the list is stored JSON).
     *
     * @return list<array{key: string, label: string, type: 'text'|'date'|'photo', required: bool, max?: int, help?: string, placeholder?: string}>
     */
    public function fieldsFor(?Product $product): array
    {
        $fields = [];

        foreach ((array) ($product?->personalisation['fields'] ?? []) as $raw) {
            $type = is_array($raw) ? ($raw['type'] ?? null) : null;
            if (! is_array($raw) || ! is_string($raw['key'] ?? null) || ! is_string($raw['label'] ?? null) || ! in_array($type, ['text', 'date', 'photo'], true)) {
                continue;
            }

            $field = ['key' => $raw['key'], 'label' => $raw['label'], 'type' => $type, 'required' => (bool) ($raw['required'] ?? false)];
            if (is_numeric($raw['max'] ?? null)) {
                $field['max'] = (int) $raw['max'];
            }
            foreach (['help', 'placeholder'] as $text) {
                if (is_string($raw[$text] ?? null)) {
                    $field[$text] = $raw[$text];
                }
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * A customer's stored answers as a checked list (they come back from JSON on the cart line, intent or order).
     *
     * @param  array<string, mixed>|null  $answers
     * @return list<array{key: string, label: string, type: string, value: string}>
     */
    public function answers(?array $answers): array
    {
        $rows = [];

        foreach ((array) ($answers['fields'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['key'] ?? null) && is_string($raw['label'] ?? null) && is_string($raw['type'] ?? null) && is_scalar($raw['value'] ?? null)) {
                $rows[] = ['key' => $raw['key'], 'label' => $raw['label'], 'type' => $raw['type'], 'value' => (string) $raw['value']];
            }
        }

        return $rows;
    }

    public function requires(?Product $product): bool
    {
        return $this->fieldsFor($product) !== [];
    }

    /**
     * Check a customer's answers against the product's fields and store any photo.
     *
     * @param  array<string, mixed>  $values  text and date answers by field key
     * @param  array<string, UploadedFile|null>  $photos  uploaded photos by field key
     * @param  array<string, mixed>|null  $previous  earlier answers, whose photos are kept unless replaced
     * @return array{fields: list<array{key: string, label: string, type: string, value: string}>}
     *
     * @throws ValidationException keyed "personalisation.{key}"
     */
    public function capture(Product $product, array $values, array $photos = [], ?array $previous = null): array
    {
        $kept = collect($this->answers($previous))->keyBy('key');
        $fields = [];
        $errors = [];

        foreach ($this->fieldsFor($product) as $field) {
            $key = $field['key'];
            $required = $field['required'];
            $value = '';

            if ($field['type'] === 'photo') {
                $photo = $photos[$key] ?? null;
                if ($photo instanceof UploadedFile) {
                    $error = $this->photoError($photo);
                    if ($error) {
                        $errors["personalisation.{$key}"] = $error;

                        continue;
                    }
                    $value = $this->storePhoto($photo);
                } elseif ($kept->has($key) && $this->photoExists($kept[$key]['value'])) {
                    $value = $kept[$key]['value'];
                }
            } elseif ($field['type'] === 'date') {
                $raw = trim((string) ($values[$key] ?? ''));
                if ($raw !== '') {
                    $date = rescue(fn () => Carbon::createFromFormat('Y-m-d', $raw), null, false);
                    if (! $date || $date->format('Y-m-d') !== $raw) {
                        $errors["personalisation.{$key}"] = __('Enter a valid date.');

                        continue;
                    }
                    $value = $raw;
                }
            } else {
                $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($values[$key] ?? ''))));
                $max = min((int) ($field['max'] ?? self::TEXT_MAX), self::TEXT_MAX);
                if (mb_strlen($value) > $max) {
                    $errors["personalisation.{$key}"] = __(':label can be at most :max characters.', ['label' => $field['label'], 'max' => $max]);

                    continue;
                }
                if ($problem = $this->rules->answerProblem($value)) {
                    $errors["personalisation.{$key}"] = $problem;

                    continue;
                }
            }

            if ($value === '') {
                if ($required) {
                    $errors["personalisation.{$key}"] = $field['type'] === 'photo'
                        ? __('Upload the photo for your :product.', ['product' => Str::lower($product->generic_name ?: 'order')])
                        : __('Enter :label.', ['label' => Str::lower($field['label'])]);
                }

                continue;
            }

            $fields[] = ['key' => $key, 'label' => $field['label'], 'type' => $field['type'], 'value' => $value];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['fields' => $fields];
    }

    /**
     * Whether answers cover every required field of the product (for lines carried over from older carts).
     *
     * @param  array<string, mixed>|null  $answers
     */
    public function isComplete(Product $product, ?array $answers): bool
    {
        $given = collect($this->answers($answers))->filter(fn ($f) => $f['value'] !== '')->pluck('key')->all();

        foreach ($this->fieldsFor($product) as $field) {
            if ($field['required'] && ! in_array($field['key'], $given, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Answers ready to show: label and text, a formatted date, or a signed link for a photo.
     *
     * @param  array<string, mixed>|null  $answers
     * @return list<array{label: string, type: string, text: ?string, url: ?string}>
     */
    public function display(?array $answers): array
    {
        $rows = [];

        foreach ($this->answers($answers) as $field) {
            $value = $field['value'];
            $rows[] = match ($field['type']) {
                'photo' => ['label' => $field['label'], 'type' => 'photo', 'text' => null, 'url' => $this->photoExists($value) ? $this->photoUrl($value) : null],
                'date' => ['label' => $field['label'], 'type' => 'date', 'text' => rescue(fn () => Carbon::parse($value)->format('j M Y'), $value, false), 'url' => null],
                default => ['label' => $field['label'], 'type' => 'text', 'text' => $value, 'url' => null],
            };
        }

        return $rows;
    }

    /**
     * A link to a personalisation photo that works for 2 hours. It is only put on pages of people who may see the
     * order (the customer, its seller, staff).
     */
    public function photoUrl(string $path): string
    {
        return URL::temporarySignedRoute('personalisation.photo', now()->addHours(2), ['path' => $path]);
    }

    public function photoExists(string $path): bool
    {
        return $this->isPhotoPath($path) && Storage::disk(self::DISK)->exists($path);
    }

    /**
     * Only files this service stored: personalisation/{name}.{jpg|png|webp}, no other folders.
     */
    public function isPhotoPath(string $path): bool
    {
        return (bool) preg_match('#^'.self::FOLDER.'/[A-Za-z0-9]{26}\.(jpg|png|webp)$#', $path);
    }

    protected function photoError(UploadedFile $photo): ?string
    {
        if (! $photo->isValid()) {
            return __('The photo could not be uploaded. Please try again.');
        }

        if ($photo->getSize() > self::PHOTO_MAX_KB * 1024) {
            return __('The photo can be at most :mb MB.', ['mb' => self::PHOTO_MAX_KB / 1024]);
        }

        $info = @getimagesize((string) $photo->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return __('Upload a JPG, PNG or WebP photo.');
        }

        return null;
    }

    protected function storePhoto(UploadedFile $photo): string
    {
        $info = (array) getimagesize((string) $photo->getRealPath());
        $extension = match ($info[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => 'jpg',
        };

        $path = self::FOLDER.'/'.Str::ulid().'.'.$extension;
        Storage::disk(self::DISK)->put($path, (string) file_get_contents((string) $photo->getRealPath()));

        return $path;
    }
}

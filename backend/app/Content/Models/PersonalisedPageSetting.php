<?php

namespace App\Content\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The personalised lamps page (/personalised-led-lamps): which lamps lead the page, and the pictures an admin chose.
 * One row. A slot without a picture shows a lamp photo picked from the shop.
 *
 * @property int $id
 * @property string $focus 'baby' (baby, child and birthday lamps first) or 'all'
 * @property array<string, int>|null $images slot => content_media id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PersonalisedPageSetting extends Model
{
    public const FOCUSES = ['baby' => 'Baby and kids lamps first', 'all' => 'All personalised lamps, newest first'];

    /** Picture slots, in page order, with where they appear. */
    public const SLOTS = [
        'hero' => 'Top of the page (behind the title)',
        'what' => 'Chapter 1: What is a personalised acrylic lamp?',
        'art' => 'Chapter 4: How your photo becomes line art',
        'gift_baby' => 'Gift tile: A new baby',
        'gift_birthday' => 'Gift tile: Birthdays',
        'gift_anniversary' => 'Gift tile: Anniversaries',
        'gift_love' => 'Gift tile: Weddings & love',
    ];

    /** For slots without a chosen picture: title words of the lamp photo that fits the slot best. */
    public const SLOT_WORDS = [
        'art' => ['photo'],
        'gift_baby' => ['baby', 'babies', 'newborn', 'kid', 'kids', 'child', 'children', 'toddler'],
        'gift_birthday' => ['birthday', 'name', 'names'],
        'gift_anniversary' => ['anniversary', 'couple'],
        'gift_love' => ['heart', 'love', 'couple', 'ring', 'wedding'],
    ];

    /** Words in a lamp's title or detail names that make it a baby or kids lamp. */
    public const BABY_WORDS = ['baby', 'babies', 'newborn', 'kid', 'kids', 'child', 'children', 'birthday', 'toddler', 'son', 'daughter', 'age'];

    protected $fillable = ['focus', 'images'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['images' => 'array', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self(['focus' => 'baby', 'images' => []]);
    }

    public function mediaIdFor(string $slot): ?int
    {
        $id = ($this->images ?? [])[$slot] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The chosen pictures that still exist, keyed by slot.
     *
     * @return Collection<string, ContentMedia>
     */
    public function media(): Collection
    {
        $ids = array_filter($this->images ?? [], fn (int $id) => $id > 0);
        if ($ids === []) {
            return collect();
        }
        $found = ContentMedia::whereIn('id', array_values($ids))->get()->keyBy('id');

        return collect($ids)->map(fn (int $id) => $found->get($id))->filter();
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields  the product's personalisation fields
     */
    public static function isBabyLamp(string $title, array $fields = []): bool
    {
        $text = $title.' '.implode(' ', array_map(fn ($f) => (string) ($f['label'] ?? ''), $fields));
        $pattern = '/(?<![a-z])('.implode('|', self::BABY_WORDS).')(?![a-z])/i';

        return preg_match($pattern, $text) === 1;
    }
}

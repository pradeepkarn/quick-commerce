<?php

namespace App\SEO\Redirects;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An old address and where it now goes (docs/prompts/redirects.md).
 *
 * @property int $id
 * @property string $source Normalised by RedirectPath::normalise()
 * @property string|null $target A site path or a full URL; empty for 410 Gone
 * @property int $status_code 301, 302 or 410
 * @property bool $is_active
 * @property string $origin manual, not_found_log, import, suggested
 * @property string|null $note
 * @property int $hits
 * @property CarbonImmutable|null $last_hit_at
 * @property int|null $created_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SeoRedirect extends Model
{
    public const STATUS_CODES = [301 => 'Permanent (301)', 302 => 'Temporary (302)', 410 => 'Gone (410)'];

    protected $table = 'seo_redirects';

    protected $fillable = ['source', 'target', 'status_code', 'is_active', 'origin', 'note', 'created_by_admin_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'is_active' => 'boolean',
            'hits' => 'integer',
            'last_hit_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SeoRedirect $redirect) {
            $redirect->source = RedirectPath::normalise($redirect->source);
        });
    }

    public function isGone(): bool
    {
        return $this->status_code === 410;
    }
}

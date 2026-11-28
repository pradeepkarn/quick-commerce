<?php

namespace App\SEO\Redirects;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An address that ended in 404, with how often (docs/prompts/redirects.md).
 *
 * @property int $id
 * @property string $path Normalised by RedirectPath::normalise()
 * @property int $hits
 * @property string|null $last_referrer
 * @property CarbonImmutable|null $first_seen_at
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $resolution redirected or ignored
 */
class NotFoundLog extends Model
{
    public $timestamps = false;

    protected $table = 'seo_not_found_logs';

    protected $fillable = ['path', 'hits', 'last_referrer', 'first_seen_at', 'last_seen_at', 'resolved_at', 'resolution'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hits' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<NotFoundLog>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('resolved_at');
    }
}

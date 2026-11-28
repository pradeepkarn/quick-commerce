<?php

namespace App\Insights\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A choice made on the cookie banner, kept as the record of consent (docs/prompts/visitor-insights.md).
 *
 * @property int $id
 * @property string|null $visitor_id
 * @property int|null $user_id
 * @property string $choice all, essential
 * @property int $version
 * @property CarbonImmutable|null $created_at
 */
class InsightConsent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'insight_consents';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}

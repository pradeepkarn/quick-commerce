<?php

namespace App\Insights\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A browser that allowed personalisation (docs/prompts/visitor-insights.md). Its ULID is in the kh_vid cookie.
 *
 * @property string $id
 * @property int|null $user_id
 * @property string $consent_choice all, essential
 * @property int $consent_version
 * @property string|null $referrer
 * @property string|null $landing_path
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $device
 * @property CarbonImmutable|null $first_seen_at
 * @property CarbonImmutable|null $last_seen_at
 */
class InsightVisitor extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'insight_visitors';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'consent_version' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<InsightEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(InsightEvent::class, 'visitor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

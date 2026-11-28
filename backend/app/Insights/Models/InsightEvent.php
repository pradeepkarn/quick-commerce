<?php

namespace App\Insights\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing a visitor did (docs/prompts/visitor-insights.md).
 *
 * @property int $id
 * @property string $visitor_id
 * @property int|null $user_id
 * @property string $type
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $path
 * @property string|null $search_query
 * @property int|null $result_count
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable|null $created_at
 */
class InsightEvent extends Model
{
    public const TYPES = [
        'page_view', 'product_view', 'search', 'category_view',
        'add_to_cart', 'remove_from_cart', 'add_to_wishlist', 'checkout_started', 'order_placed', 'video_play', 'video_like',
    ];

    public const UPDATED_AT = null;

    protected $table = 'insight_events';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'subject_id' => 'integer',
            'result_count' => 'integer',
            'meta' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}

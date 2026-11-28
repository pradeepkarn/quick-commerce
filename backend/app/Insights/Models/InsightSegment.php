<?php

namespace App\Insights\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved group of visitors, by rules (docs/prompts/visitor-insights.md, T3). See App\Insights\SegmentQuery.
 *
 * @property int $id
 * @property string $name
 * @property array{days: int, conditions: list<array{event: string, scope: string, scope_id: int|null, min: int}>, no_order: bool, customers_only: bool} $rules
 * @property int|null $created_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class InsightSegment extends Model
{
    protected $table = 'insight_segments';

    protected $fillable = ['name', 'rules', 'created_by_admin_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rules' => 'array'];
    }
}

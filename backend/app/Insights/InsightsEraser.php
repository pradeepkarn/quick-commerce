<?php

namespace App\Insights;

use App\Insights\Models\InsightConsent;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightVisitor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes visitor insights: old ones after the retention period, or everything about one person on request
 * (docs/prompts/visitor-insights.md).
 */
class InsightsEraser
{
    /** Consent records are the proof of what people chose, so they are kept longer than behaviour */
    public const CONSENT_KEEP_DAYS = 365 * 3;

    private const CHUNK = 2000;

    /**
     * @return array{events: int, visitors: int, consents: int}
     */
    public function prune(int $retentionDays): array
    {
        $cutoff = now()->subDays(max(1, $retentionDays));

        return [
            'events' => $this->deleteInChunks(InsightEvent::query()->where('created_at', '<', $cutoff)),
            'visitors' => $this->deleteInChunks(
                InsightVisitor::query()->where('last_seen_at', '<', $cutoff)
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('insight_events')->whereColumn('insight_events.visitor_id', 'insight_visitors.id')),
            ),
            'consents' => $this->deleteInChunks(InsightConsent::query()->where('created_at', '<', now()->subDays(self::CONSENT_KEEP_DAYS))),
        ];
    }

    /**
     * Everything recorded about a customer: their events, the browsers linked to them (and those browsers' events
     * from before they signed in) and their consent records.
     *
     * @return array{events: int, visitors: int, consents: int}
     */
    public function eraseUser(int $userId): array
    {
        $visitorIds = InsightVisitor::where('user_id', $userId)->pluck('id')->all();

        return DB::transaction(fn () => [
            'events' => InsightEvent::where('user_id', $userId)->orWhereIn('visitor_id', $visitorIds)->delete(),
            'visitors' => InsightVisitor::whereIn('id', $visitorIds)->delete(),
            'consents' => InsightConsent::where('user_id', $userId)->orWhereIn('visitor_id', $visitorIds)->delete(),
        ]);
    }

    /**
     * @return array{events: int, visitors: int, consents: int}
     */
    public function eraseVisitor(string $visitorId): array
    {
        return DB::transaction(fn () => [
            'events' => InsightEvent::where('visitor_id', $visitorId)->delete(),
            'visitors' => InsightVisitor::whereKey($visitorId)->delete(),
            'consents' => InsightConsent::where('visitor_id', $visitorId)->delete(),
        ]);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    private function deleteInChunks(Builder $query): int
    {
        $model = $query->getModel();
        $key = $model->getKeyName();
        $deleted = 0;

        do {
            $ids = (clone $query)->orderBy($key)->limit(self::CHUNK)->pluck($key)->all();
            if ($ids !== []) {
                $deleted += $model->newQuery()->whereIn($key, $ids)->delete();
            }
        } while (count($ids) === self::CHUNK);

        return $deleted;
    }
}

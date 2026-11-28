<?php

namespace App\Console\Commands;

use App\Insights\InsightsEraser;
use App\Insights\Models\InsightSetting;
use Illuminate\Console\Command;

/**
 * Deletes visitor insights older than the retention period set in Admin → Insights (docs/prompts/visitor-insights.md).
 */
class PruneInsightsCommand extends Command
{
    protected $signature = 'insights:prune';

    protected $description = 'Delete visitor insights older than the retention period';

    public function handle(InsightsEraser $eraser): int
    {
        $days = InsightSetting::current()->retention_days;
        $result = $eraser->prune($days);

        $this->info("Kept the last {$days} days. Deleted {$result['events']} events, {$result['visitors']} visitors and {$result['consents']} old consent records.");

        return self::SUCCESS;
    }
}

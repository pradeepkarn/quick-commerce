<?php

namespace App\Console\Commands;

use App\Enquiries\Services\EnquiryService;
use Illuminate\Console\Command;

/**
 * Deletes the files of bulk enquiries that visitors started but never sent (they did not sign in), after 2 days.
 */
class PruneEnquiryDraftsCommand extends Command
{
    protected $signature = 'enquiries:prune-drafts {--hours=48}';

    protected $description = 'Delete files of unsent bulk enquiry drafts';

    public function handle(EnquiryService $enquiries): int
    {
        $deleted = $enquiries->pruneDrafts(max(1, (int) $this->option('hours')));
        $this->info("Deleted {$deleted} unsent enquiry drafts.");

        return self::SUCCESS;
    }
}

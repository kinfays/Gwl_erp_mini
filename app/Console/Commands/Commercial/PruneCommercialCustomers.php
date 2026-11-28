<?php

namespace App\Console\Commands\Commercial;

use App\Services\Commercial\BillingUploadService;
use Illuminate\Console\Command;

/**
 * Commercial retention (docs/23-module-commercial.md): deletes the customer rows of uploads older than
 * gwl.commercial_customer_months_keep months (the monthly figures are kept for ever), discards checked uploads nobody
 * published after gwl.commercial_pending_keep_days, and deletes staged files older than gwl.commercial_staged_file_hours.
 * Scheduled daily while the module flag is on (needs the scheduler). Every rule is BillingUploadService::prune()'s.
 */
class PruneCommercialCustomers extends Command
{
    protected $signature = 'commercial:prune-customers';

    protected $description = 'Remove Commercial customer rows past the retention period, stale unpublished uploads and staged files';

    public function handle(BillingUploadService $uploads): int
    {
        if (! config('gwl.commercial_module_enabled')) {
            $this->warn('The Commercial module is switched off (GWL_COMMERCIAL_MODULE_ENABLED); nothing done.');

            return self::SUCCESS;
        }

        $result = $uploads->prune();

        $this->info(sprintf(
            'Removed %s customer rows from %d old uploads, discarded %d unpublished uploads, deleted %d staged files.',
            number_format($result['customer_rows']),
            $result['uploads_purged'],
            $result['discarded'],
            $result['files'],
        ));

        return self::SUCCESS;
    }
}

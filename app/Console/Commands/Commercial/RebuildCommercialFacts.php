<?php

namespace App\Console\Commands\Commercial;

use App\Services\Commercial\BillingUploadService;
use Illuminate\Console\Command;

/**
 * Rebuilds the Commercial facts of live uploads from their customer rows (docs/23-module-commercial.md): run it once after
 * migrating to the category groups, and it is queued by itself after every change of the groups. Every rule (live only,
 * totals checked, one transaction per upload, idempotent) is BillingUploadService::rebuildFacts()'s. It prints ids, months
 * and counts only, never a customer name or an amount.
 */
class RebuildCommercialFacts extends Command
{
    protected $signature = 'commercial:rebuild-facts {--upload= : Only this upload id} {--region= : Only the live uploads of this region id}';

    protected $description = 'Rebuild the Commercial monthly figures of live uploads from their customer rows (after a change of the category groups)';

    public function handle(BillingUploadService $uploads): int
    {
        $upload = $this->option('upload');
        $region = $this->option('region');

        foreach (['upload' => $upload, 'region' => $region] as $name => $value) {
            if ($value !== null && ! ctype_digit((string) $value)) {
                $this->error('--'.$name.' must be a number (an id).');

                return self::INVALID;
            }
        }

        $results = $uploads->rebuildFacts($upload !== null ? (int) $upload : null, $region !== null ? (int) $region : null);

        if ($results === []) {
            $this->info('No live upload to rebuild.');

            return self::SUCCESS;
        }

        $this->table(['Upload', 'Region', 'Month', 'Result', 'Customers', 'Note'], array_map(fn (array $r) => [
            $r['upload_id'], $r['region_id'], $r['period'] ?? '-', $r['status'], number_format($r['customers']), $r['message'],
        ], $results));

        $failed = count(array_filter($results, fn (array $r) => $r['status'] === 'failed'));
        $this->info(sprintf(
            'Rebuilt %d, skipped %d, failed %d.',
            count(array_filter($results, fn (array $r) => $r['status'] === 'rebuilt')),
            count(array_filter($results, fn (array $r) => $r['status'] === 'skipped')),
            $failed,
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

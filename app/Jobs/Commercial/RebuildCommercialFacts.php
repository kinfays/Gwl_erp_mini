<?php

namespace App\Jobs\Commercial;

use App\Services\Commercial\BillingUploadService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuilds the facts of every live upload after the category groups changed (docs/23-module-commercial.md): the facts hold
 * each customer's group, so a regrouping is not seen on the KPI screens until this has run. Every rule is
 * BillingUploadService::rebuildFacts()'s. Unique, so several quick edits queue one rebuild. Needs a queue worker.
 */
class RebuildCommercialFacts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public function handle(BillingUploadService $uploads): void
    {
        $uploads->rebuildFacts();
    }
}

<?php

namespace App\Models\Concerns;

/**
 * Commercial facts and customer rows are a read-only snapshot of a month's billing file (docs/23-module-commercial.md): written
 * ONLY by BillingUploadService (bulk inserts, no model events), never edited. Updating or deleting one through Eloquent is
 * refused; the only removals are BillingUploadService's purges of a replaced/discarded upload's customer rows and the
 * retention prune, which run as plain queries.
 */
trait ImmutableCommercialRow
{
    protected static function bootImmutableCommercialRow(): void
    {
        static::updating(fn () => throw new \LogicException('Commercial billing rows are a snapshot of the uploaded file and are never changed.'));
        static::deleting(fn () => throw new \LogicException('Commercial billing rows are removed only by BillingUploadService.'));
    }
}

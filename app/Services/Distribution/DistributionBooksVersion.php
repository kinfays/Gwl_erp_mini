<?php

namespace App\Services\Distribution;

use Illuminate\Support\Facades\Cache;

/**
 * A counter per region bumped after every Supply Input Volumes record, edit or void (SivService, after the commit). Anything
 * cached that is built from SIV (the NRW payload, Services/Commercial/NrwService) carries the versions of the regions it reads
 * in its key, so a reading changed in Distribution changes the figure the next time it is read. Bumping is one cache write;
 * stale entries expire on their own. The twin of Services/Commercial/CommercialBooksVersion.
 */
class DistributionBooksVersion
{
    public static function current(int $regionId): int
    {
        return (int) Cache::get(self::cacheKey($regionId), 0);
    }

    public static function touch(int $regionId): void
    {
        Cache::forever(self::cacheKey($regionId), self::current($regionId) + 1);
    }

    /** @param iterable<int> $regionIds */
    public static function fingerprint(iterable $regionIds): string
    {
        $ids = collect($regionIds)->map(fn ($id) => (int) $id)->unique()->sort()->values();

        return $ids->map(fn (int $id) => $id.'.'.self::current($id))->implode('-') ?: 'none';
    }

    private static function cacheKey(int $regionId): string
    {
        return 'distribution:books-version:r'.$regionId;
    }
}

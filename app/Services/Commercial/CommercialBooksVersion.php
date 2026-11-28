<?php

namespace App\Services\Commercial;

use Illuminate\Support\Facades\Cache;

/**
 * A counter per region bumped after every publish, void or target change (BillingUploadService, TargetService). Every cached
 * Commercial payload carries the versions of the regions it reads in its key, so a figure is cached for speed but never shown
 * after a change: the next read simply misses. Bumping is one cache write; stale entries expire on their own.
 */
class CommercialBooksVersion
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
        return 'commercial:books-version:r'.$regionId;
    }
}

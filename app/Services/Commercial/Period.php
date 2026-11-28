<?php

namespace App\Services\Commercial;

use App\Models\ComUpload;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Bill months in Commercial. A month is always its first day. Every table stores it in the format Eloquent's `date` cast writes
 * on the connection (`Y-m-d 00:00:00` on SQLite, a DATE on MySQL), so plain-query inserts and model writes agree and periods
 * compare correctly across tables. Equality with a PHP value uses whereDate().
 */
class Period
{
    public static function month(CarbonInterface|string $value): Carbon
    {
        return Carbon::parse($value)->startOfMonth()->startOfDay();
    }

    /** The value written to (or compared with) a period column. */
    public static function db(CarbonInterface|string $value): string
    {
        return (new ComUpload)->fromDateTime(self::month($value));
    }

    /** "2026-07" from a query string, else null. */
    public static function fromKey(mixed $key): ?Carbon
    {
        return is_string($key) && preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $key, $m)
            ? Carbon::create((int) $m[1], (int) $m[2], 1)->startOfDay()
            : null;
    }

    public static function key(CarbonInterface $month): string
    {
        return $month->format('Y-m');
    }

    public static function label(CarbonInterface $month): string
    {
        return $month->format('F Y');
    }

    public static function endOf(CarbonInterface $month): Carbon
    {
        return Carbon::parse($month)->endOfMonth()->startOfDay();
    }
}

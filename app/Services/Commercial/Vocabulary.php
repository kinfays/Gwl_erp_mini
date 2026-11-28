<?php

namespace App\Services\Commercial;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The words of the billing file, each defined ONCE (docs/23-module-commercial.md section 2). BillingUploadService applies them
 * while it reads a file and stores the result (is_private, meter_status, bill_status, is_disconnected), so every query, screen,
 * count and export reads the stored values and never re-derives them.
 *
 *  - Private = service category 611 only; everything else is "Others". The module opens on Private.
 *  - Meter status: W working, F faulty, N no meter, U (or blank / anything else) unknown.
 *  - Bill status: REGULAR, UNBILLED, and both ESTIMATE and ESTIMATED count as ESTIMATED.
 *  - Disconnected: the account status says so ("DISCONNECTED", "Disconn.", ...).
 *  - Dates 1900-01-01 and 2000-01-01 mean "none" (stored as NULL).
 *  - Billed: the month total is above zero. Owed (arrears): a balance above zero; a negative balance is a credit, never netted.
 */
class Vocabulary
{
    public const PRIVATE_CATEGORY = '611';

    public const PRIVATE = 'private';

    public const OTHERS = 'others';

    public const ALL = 'all';

    /** The switch on every screen, Private first (the default). */
    public const SEGMENTS = [self::PRIVATE => 'Private', self::OTHERS => 'Others', self::ALL => 'All'];

    public const METER_WORKING = 'W';

    public const METER_FAULTY = 'F';

    public const METER_NONE = 'N';

    public const METER_UNKNOWN = 'U';

    public const METER_STATUSES = [
        self::METER_WORKING => 'Working meter',
        self::METER_FAULTY => 'Faulty meter',
        self::METER_NONE => 'No meter',
        self::METER_UNKNOWN => 'Unknown',
    ];

    public const BILL_REGULAR = 'REGULAR';

    public const BILL_UNBILLED = 'UNBILLED';

    public const BILL_ESTIMATED = 'ESTIMATED';

    public const SENTINEL_DATES = ['1900-01-01', '2000-01-01'];

    public static function isPrivate(?string $category): bool
    {
        return self::category($category) === self::PRIVATE_CATEGORY;
    }

    /** "611", " 611 ", 611.0 -> "611". */
    public static function category(mixed $category): string
    {
        $text = trim((string) $category);

        return preg_match('/^\d+(\.0+)?$/', $text) ? (string) (int) $text : strtoupper($text);
    }

    public static function segmentOf(?string $category): string
    {
        return self::isPrivate($category) ? self::PRIVATE : self::OTHERS;
    }

    public static function segment(?string $segment): string
    {
        return array_key_exists((string) $segment, self::SEGMENTS) ? (string) $segment : self::PRIVATE;
    }

    /** Efficiency (actual against target) exists only on the Private view: targets apply to Private only. */
    public static function hasTargets(string $segment): bool
    {
        return $segment === self::PRIVATE;
    }

    /**
     * Narrows a fact or customer query to a segment, by the stored flag (`is_private` on customer and category rows, `segment`
     * on route and meter rows).
     */
    public static function applySegment(EloquentBuilder|QueryBuilder $query, string $segment, string $column = 'is_private'): EloquentBuilder|QueryBuilder
    {
        if ($segment === self::ALL) {
            return $query;
        }

        return str_ends_with($column, 'segment')
            ? $query->where($column, $segment)
            : $query->where($column, $segment === self::PRIVATE);
    }

    public static function meterStatus(mixed $raw): string
    {
        $code = strtoupper(trim((string) $raw));

        return in_array($code, [self::METER_WORKING, self::METER_FAULTY, self::METER_NONE], true) ? $code : self::METER_UNKNOWN;
    }

    public static function billStatus(mixed $raw): ?string
    {
        $text = strtoupper(trim((string) $raw));

        return match (true) {
            $text === '' => null,
            in_array($text, ['ESTIMATE', 'ESTIMATED'], true) => self::BILL_ESTIMATED,
            default => mb_substr($text, 0, 20),
        };
    }

    public static function isEstimated(?string $billStatus): bool
    {
        return $billStatus === self::BILL_ESTIMATED;
    }

    public static function isUnbilled(?string $billStatus): bool
    {
        return $billStatus === self::BILL_UNBILLED;
    }

    public static function isFaultyOrNoMeter(string $meterStatus): bool
    {
        return in_array($meterStatus, [self::METER_FAULTY, self::METER_NONE], true);
    }

    public static function isDisconnected(?string $accountStatus): bool
    {
        return str_contains(strtoupper((string) $accountStatus), 'DISCON');
    }

    public static function isSentinelDate(string $ymd): bool
    {
        return in_array($ymd, self::SENTINEL_DATES, true);
    }

    public static function segmentLabel(string $segment): string
    {
        return self::SEGMENTS[$segment] ?? self::SEGMENTS[self::PRIVATE];
    }
}

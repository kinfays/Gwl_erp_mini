<?php

namespace App\Services\Commercial;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The words of the billing file, each defined ONCE (docs/23-module-commercial.md section 2). BillingUploadService applies them
 * while it reads a file and stores the result (meter_status, bill_status, is_disconnected), so every query, screen,
 * count and export reads the stored values and never re-derives them.
 *
 *  - The customer groups (Private, MDAs, Others) are NOT defined here: CategoryGroups is the only place that maps a category to
 *    its group. This class only names the switch (Private | MDAs | Others | All, Private first and the default).
 *  - Meter status: W working, F faulty, N no meter, U (or blank / anything else) unknown.
 *  - Bill status: REGULAR, UNBILLED, and both ESTIMATE and ESTIMATED count as ESTIMATED.
 *  - Account status: the billing system's four-letter codes (ACCOUNT_STATUSES). Disconnected = DISC, DISN or DISO.
 *  - Dates 1900-01-01 and 2000-01-01 mean "none" (stored as NULL).
 *  - Billed: the month total is above zero. Owed (arrears): a balance above zero; a negative balance is a credit, never netted.
 */
class Vocabulary
{
    /**
     * The same value as CategoryGroups::PRIVATE (a test pins it). Written as a literal on purpose: Pint's lowercase_keywords
     * rule rewrites `const PRIVATE = CategoryGroups::PRIVATE` to `const private`, which breaks every self::PRIVATE.
     */
    public const PRIVATE = 'private';

    public const MDA = CategoryGroups::MDA;

    public const OTHERS = CategoryGroups::OTHERS;

    public const ALL = 'all';

    /**
     * The switch on every screen, Private first (the default). "All" is never stored: it is the sum of the three groups. The
     * group whose key is `mda` is "Government (MDAs)" here and "Government" in narrow table headings (SHORT_LABELS).
     */
    public const SEGMENTS = [self::PRIVATE => 'Private', self::MDA => 'Government (MDAs)', self::OTHERS => 'Others', self::ALL => 'All'];

    /** Narrow table headings. "Total" is Private + Government (Others never counts towards a target). */
    public const SHORT_LABELS = [self::PRIVATE => 'Private', self::MDA => 'Government', self::OTHERS => 'Others', self::ALL => 'Total'];

    /** The label of the All view's efficiency: it is the Total (Private + Government) efficiency. */
    public const TOTAL_EFFICIENCY_LABEL = 'Total (Private + Government), Others not included';

    /** Old or loose spellings of the switch in a link (?segment=mdas, ?segment=MDA). An old Private link means the new Private group. */
    public const SEGMENT_ALIASES = ['mdas' => self::MDA, 'other' => self::OTHERS];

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

    /** The account status codes of the billing system (confirmed by the Commercial team). */
    public const ACCOUNT_STATUSES = [
        'ACTB' => 'Active, billing',
        'ACTN' => 'Active, non-billing',
        'DISC' => 'Disconnected',
        'DISN' => 'Disconnected, non-payment',
        'DISO' => 'Disconnected, other reasons',
        'CNTL' => 'Control account',
        'HOLD' => 'Billing on hold',
        'NFLO' => 'No flow',
        'SUSP' => 'Suspended',
        'TRFR' => 'Transferred',
        'VACN' => 'Vacant account',
    ];

    /** The three disconnected statuses. */
    public const DISCONNECTED_STATUSES = ['DISC', 'DISN', 'DISO'];

    /** A switch value from a link or the screen: private | mda | others | all (anything else is Private, the default). */
    public static function segment(?string $segment): string
    {
        $value = strtolower(trim((string) $segment));
        $value = self::SEGMENT_ALIASES[$value] ?? $value;

        return array_key_exists($value, self::SEGMENTS) ? $value : self::PRIVATE;
    }

    /**
     * Whether a view has targets and efficiency: Private and Government (MDAs) have their own, All shows the Total (Private +
     * Government) one; Others has none.
     */
    public static function hasTargets(string $segment): bool
    {
        return in_array($segment, [self::PRIVATE, self::MDA, self::ALL], true);
    }

    /**
     * Narrows a FACT query to a group by its stored `segment` (written from CategoryGroups when the facts are built). Customer
     * rows have no stored group: narrow them with CategoryGroups::applyToCustomers().
     */
    public static function applySegment(EloquentBuilder|QueryBuilder $query, string $segment, string $column = 'segment'): EloquentBuilder|QueryBuilder
    {
        return $segment === self::ALL ? $query : $query->where($column, $segment);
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

    /** DISC, DISN or DISO (a spelled-out "Disconnected..." counts too). */
    public static function isDisconnected(?string $accountStatus): bool
    {
        $code = strtoupper(trim((string) $accountStatus));

        return in_array($code, self::DISCONNECTED_STATUSES, true) || str_starts_with($code, 'DISCON');
    }

    /** "ACTB" -> "Active, billing (ACTB)"; an unknown code is shown as it is; blank -> "-". */
    public static function statusLabel(?string $accountStatus): string
    {
        $code = strtoupper(trim((string) $accountStatus));

        if ($code === '') {
            return '-';
        }

        return isset(self::ACCOUNT_STATUSES[$code]) ? self::ACCOUNT_STATUSES[$code].' ('.$code.')' : (string) $accountStatus;
    }

    /** "611" -> "Domestic Metered (611)" (the names live in com_category_groups, read by CategoryGroups). */
    public static function categoryLabel(?string $category): string
    {
        return CategoryGroups::label($category);
    }

    public static function isSentinelDate(string $ymd): bool
    {
        return in_array($ymd, self::SENTINEL_DATES, true);
    }

    public static function segmentLabel(string $segment): string
    {
        return self::SEGMENTS[$segment] ?? self::SEGMENTS[self::PRIVATE];
    }

    /** "Private", "Government", "Others", "Total" (for narrow table headings). */
    public static function shortLabel(string $segment): string
    {
        return self::SHORT_LABELS[$segment] ?? self::SHORT_LABELS[self::PRIVATE];
    }
}

<?php

namespace App\Services\Commercial;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The words of the billing file, each defined ONCE (docs/23-module-commercial.md section 2). BillingUploadService applies them
 * while it reads a file and stores the result (meter_status, bill_status, is_disconnected), so every query, screen,
 * count and export reads the stored values and never re-derives them.
 *
 *  - The customer groups are NOT defined here: CategoryGroups is the only place that maps a category to its group and says which
 *    groups count (countedSegments(): Private and Government (MDAs)). This class only names the switch (Private | Government
 *    (MDAs) | All, Private first and the default; All = Private + Government) and narrows a fact query to it (applySegment()).
 *  - Meter status: W working, F faulty, N no meter, U (or blank / anything else) unknown.
 *  - Bill status: REGULAR, UNBILLED and the two estimates, kept apart (ESTIMATES): ESTIMATE = "Estimate (No meter or Faulty
 *    Meter)", ESTIMATED = "Estimate (System Generated)". Together they are "billed on an estimate" (isEstimated()). The bill
 *    status is the definition: the meter status never decides which estimate a bill is.
 *  - Account status: the billing system's four-letter codes (ACCOUNT_STATUSES). Disconnected = DISC or DISN
 *    (DISCONNECTED_STATUSES, the ONE list: the upload stores is_disconnected from it, and Customer growth and the Debtors'
 *    "disconnected and still owing" both read that stored flag). DISO and every other status are not disconnected.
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

    public const ALL = 'all';

    /**
     * The switch on every screen, Private first (the default). "All" is never stored: it is Private + Government, the same as the
     * Total used by targets. The group whose key is `mda` is "Government (MDAs)" here and "Government" in narrow table headings
     * (SHORT_LABELS). An old `?segment=others` link (or anything else) quietly becomes Private.
     */
    public const SEGMENTS = [self::PRIVATE => 'Private', self::MDA => 'Government (MDAs)', self::ALL => 'All'];

    /** Narrow table headings. "Total" is Private + Government. */
    public const SHORT_LABELS = [self::PRIVATE => 'Private', self::MDA => 'Government', self::ALL => 'Total'];

    /** Loose spellings of the switch in a link (?segment=mdas, ?segment=MDA). */
    public const SEGMENT_ALIASES = ['mdas' => self::MDA];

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

    /** "Estimate (System Generated)": a working meter the reader could not get to; billed from the average of past consumption. */
    public const BILL_ESTIMATED = 'ESTIMATED';

    /** "Estimate (No meter or Faulty Meter)": no meter or a faulty one; billed on the number of people using water in the house. */
    public const BILL_ESTIMATE = 'ESTIMATE';

    /**
     * The two estimates, each defined ONCE: the bill status value, its label and the explanation shown as an info tooltip.
     * Keys are the stored bill status values.
     */
    public const ESTIMATES = [
        self::BILL_ESTIMATED => [
            'key' => 'estimate_system',
            'label' => 'Estimate (System Generated)',
            'info' => 'The customer has a working meter but the reader could not get to it. The bill is system generated from the average of the customer\'s previous consumption.',
        ],
        self::BILL_ESTIMATE => [
            'key' => 'estimate_no_meter',
            'label' => 'Estimate (No meter or Faulty Meter)',
            'info' => 'The customer has no meter or a faulty meter. The bill is an estimate based on the number of people using water in the house.',
        ],
    ];

    /** Both estimates together (the share used by NRW, "Things to look at" and the Dashboard). */
    public const ESTIMATED_LABEL = 'Billed on an estimate';

    /**
     * The words of every bill status shown on its own (the Breakdown tab): Regular and Unbilled here, the two estimates from
     * ESTIMATES (never retyped). Keys are the stored bill status values.
     */
    public const BILL_STATUS_LABELS = [
        self::BILL_REGULAR => 'Regular',
        self::BILL_ESTIMATED => self::ESTIMATES[self::BILL_ESTIMATED]['label'],
        self::BILL_ESTIMATE => self::ESTIMATES[self::BILL_ESTIMATE]['label'],
        self::BILL_UNBILLED => 'Unbilled',
    ];

    /**
     * The label of the owed figure (the sum of balances above zero; FactReader `owed`, ArrearsAgeService `owed`) wherever a TOTAL
     * is shown. A single account's balance owed keeps its plain words on the Debtors and Customer growth lists.
     */
    public const TOTAL_ARREARS = 'Total Arrears';

    public const TOTAL_ARREARS_INFO = 'Sum of the customer balances above zero. Customer credits are not netted off, so this can be higher than the Closing Balance.';

    public const CLOSING_BALANCE_INFO = 'Sum of every account\'s Balance Due in the Detailed Billing Report, credits included. The billing system\'s own category summary is built a different way and can differ.';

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

    /**
     * The disconnected statuses: the ONE list (the upload stores is_disconnected from it; Customer growth and the Debtors read
     * that flag). DISO ("disconnected, other reasons"), SUSP, VACN, HOLD, NFLO, TRFR, CNTL and a blank status are not.
     */
    public const DISCONNECTED_STATUSES = ['DISC', 'DISN'];

    /** A switch value from a link or the screen: private | mda | all (anything else, an old `others` included, is Private). */
    public static function segment(?string $segment): string
    {
        $value = strtolower(trim((string) $segment));
        $value = self::SEGMENT_ALIASES[$value] ?? $value;

        return array_key_exists($value, self::SEGMENTS) ? $value : self::PRIVATE;
    }

    /** Whether a view has targets and efficiency: Private and Government (MDAs) their own, All the Total (Private + Government). */
    public static function hasTargets(string $segment): bool
    {
        return in_array($segment, [self::PRIVATE, self::MDA, self::ALL], true);
    }

    /**
     * Narrows a FACT query to a group by its stored `segment` (written from CategoryGroups when the facts are built): Private or
     * Government their own rows, anything else (All) the counted groups together (CategoryGroups::countedSegments()). A Not
     * counted fact is never read. Customer rows have no stored group: narrow them with CategoryGroups::applyToCustomers().
     */
    public static function applySegment(EloquentBuilder|QueryBuilder $query, string $segment, string $column = 'segment'): EloquentBuilder|QueryBuilder
    {
        return CategoryGroups::isCounted($segment) ? $query->where($column, $segment) : $query->whereIn($column, CategoryGroups::countedSegments());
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
            $text === self::BILL_ESTIMATE => self::BILL_ESTIMATE,
            $text === self::BILL_ESTIMATED => self::BILL_ESTIMATED,
            default => mb_substr($text, 0, 20),
        };
    }

    /** Billed on an estimate: either of the two estimates. */
    public static function isEstimated(?string $billStatus): bool
    {
        return $billStatus === self::BILL_ESTIMATED || $billStatus === self::BILL_ESTIMATE;
    }

    /** Estimate (No meter or Faulty Meter): bill status ESTIMATE. */
    public static function isEstimateNoMeter(?string $billStatus): bool
    {
        return $billStatus === self::BILL_ESTIMATE;
    }

    /** Estimate (System Generated): bill status ESTIMATED. */
    public static function isEstimateSystem(?string $billStatus): bool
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

    /** The status is in DISCONNECTED_STATUSES (DISC or DISN), the one list. */
    public static function isDisconnected(?string $accountStatus): bool
    {
        return in_array(strtoupper(trim((string) $accountStatus)), self::DISCONNECTED_STATUSES, true);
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

    /** "Private", "Government", "Total" (for narrow table headings). */
    public static function shortLabel(string $segment): string
    {
        return self::SHORT_LABELS[$segment] ?? self::SHORT_LABELS[self::PRIVATE];
    }
}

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
 *  - Account status: the billing system's four-letter codes (ACCOUNT_STATUSES). Disconnected = DISC, DISN or DISO.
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

    /**
     * Service category names, by code, as the billing system lists them. A code that is not here is shown as "Category <code>"
     * (999 appears in files but its name was not given).
     */
    public const CATEGORIES = [
        '601' => 'Vacant',
        '602' => 'Bulk supply free zones',
        '605' => 'Tanker service',
        '609' => 'Non residential',
        '610' => 'Commercial water sale',
        '611' => 'Domestic metered',
        '612' => 'Commercial',
        '613' => 'Industrial',
        '614' => 'Private institution',
        '615' => 'Sachet water',
        '616' => 'Domestic sewer',
        '617' => 'Commercial sewer',
        '618' => 'Industrial sewer',
        '619' => 'Institution sewer',
        '620' => 'Security services',
        '621' => 'Ministries, departments and agencies',
        '622' => 'Metropolitan, municipal and district assemblies',
        '623' => '1st cycle institution',
        '624' => '2nd cycle institution',
        '625' => 'Municipal sewer',
        '626' => 'Government sewer',
        '627' => 'Post & telecom',
        '628' => 'Broadcasting',
        '629' => '3rd cycle institution',
        '630' => 'Bottled water and drinks',
        '631' => 'Intra company sales',
        '632' => 'Ports and harbours',
        '633' => 'Bottled water and drinks sewer',
        '635' => 'Tanker owners',
        '641' => 'Standpipes',
        '642' => 'Hand pumps',
        '643' => 'Metered standpipes',
        '651' => 'Reconnection fee',
        '652' => 'New service connection fee',
        '653' => 'Meter rent charges',
        '654' => 'Transport charges',
        '662' => 'Rental from G. House',
        '672' => 'Transport hire',
        '674' => 'Other revenue',
    ];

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

    /** "611" -> "Domestic metered (611)"; an unnamed code -> "Category 621". */
    public static function categoryLabel(?string $category): string
    {
        $code = self::category($category);

        if ($code === '') {
            return '-';
        }

        return isset(self::CATEGORIES[$code]) ? self::CATEGORIES[$code].' ('.$code.')' : 'Category '.$code;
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

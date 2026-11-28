<?php

namespace App\Services\Commercial;

/**
 * The ONLY place for Commercial efficiency, month / year-to-date targets and ratios (docs/23-module-commercial.md section 2).
 *
 *  - Targets apply to Private only: a yearly target per district per KPI; month target = annual / 12.
 *  - Efficiency = actual / monthly target x 100, shown ONLY on the Private view. A year with no target has none (blank, not 0,
 *    never carried over from another year).
 *  - Year to date compares the months uploaded so far with annual x months uploaded / 12.
 *  - The region target is the sum of its districts' targets, blank unless every district with figures that year has one.
 *  - Collection ratio = collection / billing (separate from efficiency). Every ratio is null on a zero denominator.
 *
 * Sales are m3 (decimal strings, bcmath); billing and collection are integer pesewas.
 */
class CommercialKpiService
{
    public const KPIS = ['sales' => 'Sales', 'billing' => 'Billing', 'collection' => 'Collection'];

    public const UNITS = ['sales' => 'm3', 'billing' => 'GH¢', 'collection' => 'GH¢'];

    // ------------------------------------------------------------------ targets

    /** The month target of a yearly target (annual / 12), null without one. Sales "1234.500", money pesewas. */
    public function monthTarget(string $kpi, string|int|null $annual): string|int|null
    {
        return $this->targetFor($kpi, $annual, 1);
    }

    /** annual x months / 12, null without a target or months. */
    public function targetFor(string $kpi, string|int|null $annual, int $months): string|int|null
    {
        if ($annual === null || $months < 1) {
            return null;
        }

        $value = bcdiv(bcmul((string) $annual, (string) $months, 6), '12', 6);

        return $kpi === 'sales' ? Decimal::round($value, 3) : (int) Decimal::round($value, 0);
    }

    /**
     * Efficiency in percent (one decimal), actual against annual x months / 12. Worked out from the annual figure so the
     * rounding of the month target never shows. Null without a target or on a zero target.
     */
    public function efficiency(string|int|null $actual, string|int|null $annual, int $months = 1): ?float
    {
        if ($actual === null || $annual === null || $months < 1 || bccomp((string) $annual, '0', 6) === 0) {
            return null;
        }

        $ratio = bcdiv(bcmul((string) $actual, '1200', 6), bcmul((string) $annual, (string) $months, 6), 6);

        return (float) Decimal::round($ratio, 1);
    }

    /**
     * The region's yearly target of one KPI: the sum of its districts' targets, null unless every district that counts has one.
     * `$counting` = the districts with figures that year (when none has figures yet: every district of the region).
     *
     * @param  array<int, array{sales: string|null, billing: int|null, collection: int|null}>  $targets  by district id
     * @param  iterable<int>  $counting
     */
    public function regionTarget(string $kpi, array $targets, iterable $counting): string|int|null
    {
        $ids = collect($counting)->map(fn ($id) => (int) $id)->unique();

        if ($ids->isEmpty()) {
            return null;
        }

        $total = $kpi === 'sales' ? '0.000' : 0;

        foreach ($ids as $id) {
            $value = $targets[$id][$kpi] ?? null;

            if ($value === null) {
                return null;
            }

            $total = $kpi === 'sales' ? Volume::add($total, $value) : $total + (int) $value;
        }

        return $total;
    }

    // ------------------------------------------------------------------ ratios

    /** collection / billing as a fraction (1.03 = GH¢ 103 collected for every GH¢ 100 billed); null when nothing was billed. */
    public function collectionRatio(?int $collection, ?int $billing): ?float
    {
        $ratio = Decimal::ratio($collection, $billing, 6);

        return $ratio === null ? null : (float) $ratio;
    }

    /** "GH¢ 103 collected for every GH¢ 100 billed", or a plain sentence when nothing was billed. */
    public function collectionRatioSentence(?float $ratio): string
    {
        return $ratio === null
            ? 'Nothing was billed, so there is no collection ratio.'
            : 'GH¢ '.number_format($ratio * 100, 0).' collected for every GH¢ 100 billed';
    }

    /** part / whole x 100 (one decimal), null on a zero whole. */
    public function share(string|int|null $part, string|int|null $whole): ?float
    {
        $ratio = Decimal::ratio($part ?? 0, $whole, 6);

        return $ratio === null ? null : (float) Decimal::round(bcmul($ratio, '100', 6), 1);
    }

    /** Change from one value to the next in percent (one decimal); null when there is nothing to compare with. */
    public function change(string|int|null $now, string|int|null $before): ?float
    {
        if ($now === null || $before === null || bccomp((string) $before, '0', 6) === 0) {
            return null;
        }

        $ratio = bcdiv(bcsub((string) $now, (string) $before, 6), ltrim((string) $before, '-'), 6);

        return (float) Decimal::round(bcmul($ratio, '100', 6), 1);
    }

    /** green at 100 % and above, amber from 85 %, red below; null without an efficiency. */
    public function tone(?float $efficiency): ?string
    {
        return match (true) {
            $efficiency === null => null,
            $efficiency >= 100 => 'success',
            $efficiency >= 85 => 'warning',
            default => 'danger',
        };
    }
}

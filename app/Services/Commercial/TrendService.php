<?php

namespace App\Services\Commercial;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Trends and insights (docs/23-module-commercial.md section 6), from the facts of live uploads of the region on screen
 * (optionally one district of the viewer's reach): this month and its efficiency, against last month, against the same month
 * last year (once it exists), year to date, the 3-month average, each with an arrow; the billing quality (not billed, the two
 * estimates and both together: customers, their share, billed this month and its share of the group's billing); meter health;
 * owed balance and credits; the category mix; the collection ratio over time; the year-to-date efficiency. Every ratio,
 * share, change and efficiency is CommercialKpiService's; the two estimates are Vocabulary::ESTIMATES. Trends need at least 3
 * uploaded months.
 */
class TrendService
{
    public const MIN_MONTHS = 3;

    /** Arrows: steady when a change is within this % (or, for efficiency, this many percentage points). */
    public const STEADY_PERCENT = 2.0;

    public function __construct(
        protected CommercialScope $scope,
        protected FactReader $facts,
        protected CommercialKpiService $kpi,
    ) {}

    public function trends(User $user, string $month, string $segment, ?int $districtId = null, int|string|null $region = null): array
    {
        $segment = Vocabulary::segment($segment);
        $regionId = $this->scope->regionFor($user, $region);

        if (! $regionId) {
            return ['enough' => false, 'months' => 0];
        }

        $districts = $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId);

        if ($districtId) {
            $districts->whereKey($districtId);
        }

        $names = $districts->orderBy('district_name')->pluck('districts.district_name', 'districts.id')->all();
        $ids = array_map('intval', array_keys($names));
        $key = 'commercial:trends:v2:'.md5($this->scope->keyFor($user).'|'.$regionId.'|'.$month.'|'.$segment.'|'.$districtId.'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), function () use ($regionId, $ids, $names, $month, $segment) {
            $uploads = array_filter($this->facts->liveMonths($regionId), fn (string $key) => $key <= $month, ARRAY_FILTER_USE_KEY);
            $uploads = array_reverse(array_slice($uploads, 0, 24, true), true);
            $byUpload = $this->facts->districtFigures(array_values($uploads), $ids, $segment);
            $series = [];
            $figures = [];

            foreach ($uploads as $key => $uploadId) {
                $f = array_reduce($byUpload[$uploadId] ?? [], fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
                $figures[$key] = $f;
                $series[] = [
                    'month' => $key,
                    'sales' => $f['sales'],
                    'billing' => $f['billing'],
                    'collection' => $f['collection'],
                    'accounts' => $f['accounts'],
                    'owed' => $f['owed'],
                    'credit' => $f['credit'],
                    'collection_ratio' => $this->kpi->collectionRatio($f['collection'], $f['billing']),
                    'unbilled_share' => $this->kpi->share($f['unbilled'], $f['accounts']),
                    // Billed on an estimate (both estimates together), a share of customers: the same maths as before.
                    'estimated_share' => $this->kpi->share($f['estimated'], $f['accounts']),
                ];
            }

            $current = end($series) ?: null;
            $count = count($series);
            $uploadId = $uploads[$month] ?? null;
            $monthKeys = array_keys($uploads);
            $position = array_search($month, $monthKeys, true);
            $previousMonth = $position !== false && $position > 0 ? $monthKeys[$position - 1] : null;

            // This month's efficiency (and the previous uploaded month's, for its arrow): CommercialKpiService's.
            $targets = $names !== [] && $uploadId ? $this->kpi->totalFor($regionId, $names, $month, $segment) : null;
            $previousTargets = $names !== [] && $previousMonth ? $this->kpi->totalFor($regionId, $names, $previousMonth, $segment) : null;
            $headline = [];

            foreach (array_keys(CommercialKpiService::KPIS) as $kpi) {
                $headline[$kpi] = $this->headline($kpi, $series, $month) + $this->efficiencyCell(
                    $targets['kpis'][$kpi]['efficiency'] ?? null,
                    $previousTargets['kpis'][$kpi]['efficiency'] ?? null,
                    (bool) ($targets['has_targets'] ?? false),
                );
            }

            $meters = $uploadId ? ($this->facts->meterFigures([$uploadId], $ids, $segment)[$uploadId] ?? []) : [];
            $meterRows = [];
            $meterAccounts = array_sum(array_column($meters, 'accounts'));
            $billing = $current['billing'] ?? 0;

            foreach (Vocabulary::METER_STATUSES as $code => $label) {
                $m = $meters[$code] ?? ['accounts' => 0, 'estimated' => 0, 'billing' => 0, 'collection' => 0];
                $meterRows[] = $m + [
                    'code' => $code,
                    'label' => $label,
                    'share' => $this->kpi->share($m['accounts'], $meterAccounts),
                    // Billed this month and its share of the group's billing this month (the same total for every row).
                    'billing_share' => $this->kpi->share($m['billing'], $billing),
                    'collection_ratio' => $this->kpi->collectionRatio($m['collection'], $m['billing']),
                ];
            }

            $categories = $uploadId ? ($this->facts->categoryFigures([$uploadId], $ids, $segment)[$uploadId] ?? []) : [];
            $mix = [];

            foreach ($categories as $code => $f) {
                $mix[] = [
                    'category' => (string) $code,
                    'category_label' => Vocabulary::categoryLabel((string) $code),
                    'group' => CategoryGroups::groupLabel(CategoryGroups::segmentOf((string) $code)),
                    'accounts' => $f['accounts'],
                    'billing' => $f['billing'],
                    'collection' => $f['collection'],
                    'billing_share' => $this->kpi->share($f['billing'], $current['billing'] ?? 0),
                    'collection_share' => $this->kpi->share($f['collection'], $current['collection'] ?? 0),
                ];
            }

            usort($mix, fn ($a, $b) => $b['billing'] <=> $a['billing']);

            return [
                'enough' => $count >= self::MIN_MONTHS,
                'months' => $count,
                'month' => $month,
                'previous_month' => $previousMonth,
                'segment' => $segment,
                'series' => $series,
                'current' => $current,
                'headline' => $headline,
                'quality' => $uploadId ? $this->quality($figures[$month]) : null,
                'meters' => $meterRows,
                'categories' => $mix,
                // Year-to-date efficiency (CommercialKpiService's definitions).
                'targets' => $targets,
            ];
        });
    }

    /**
     * The billing quality of the month: not billed, the two estimates (Vocabulary::ESTIMATES) and both together. Per row:
     * customers and their share of the customers, billed this month and its share of the group's billing this month (the
     * same total for every row, so the rows compare; null on a zero total). The two estimates are blank ("not split") for a
     * month read before they were kept apart.
     */
    public function quality(array $f): array
    {
        $row = fn (string $key, string $label, ?string $info, ?int $customers, ?int $billed) => [
            'key' => $key,
            'label' => $label,
            'info' => $info,
            'customers' => $customers,
            'customer_share' => $customers === null ? null : $this->kpi->share($customers, $f['accounts']),
            'billed' => $billed,
            'value_share' => $billed === null ? null : $this->kpi->share($billed, $f['billing']),
        ];
        $system = Vocabulary::ESTIMATES[Vocabulary::BILL_ESTIMATED];
        $noMeter = Vocabulary::ESTIMATES[Vocabulary::BILL_ESTIMATE];

        return [
            'split' => $f['estimate_system'] !== null && $f['estimate_no_meter'] !== null,
            'billing' => $f['billing'],
            'rows' => [
                $row('unbilled', 'Not billed this month', 'Bill status UNBILLED: the customer received no bill this month.', $f['unbilled'], $f['unbilled_billing']),
                $row($system['key'], $system['label'], $system['info'], $f['estimate_system'], $f['estimate_system_billing']),
                $row($noMeter['key'], $noMeter['label'], $noMeter['info'], $f['estimate_no_meter'], $f['estimate_no_meter_billing']),
                $row('estimated', Vocabulary::ESTIMATED_LABEL, 'Both estimates together.', $f['estimated'], $f['estimated_billing']),
            ],
        ];
    }

    /**
     * This month, against last month, against the same month last year, year to date and the 3-month average of one KPI, each
     * comparison with its arrow (up / down / steady within STEADY_PERCENT, null without a comparison):
     *  - this month: against the average of the three uploaded months before it (what "Direction" said before);
     *  - against last month / against the same month last year: the change itself;
     *  - 3-month average: that average against the one a month earlier (needs four earlier uploaded months).
     */
    protected function headline(string $kpi, array $series, string $month): array
    {
        $byMonth = array_column($series, $kpi, 'month');
        $now = $byMonth[$month] ?? null;
        $keys = array_keys($byMonth);
        $position = array_search($month, $keys, true);
        $previous = $position !== false && $position > 0 ? $byMonth[$keys[$position - 1]] : null;
        $lastYear = $byMonth[(((int) substr($month, 0, 4)) - 1).substr($month, 4)] ?? null;
        $average = $position !== false ? $this->average($kpi, $byMonth, $keys, $position) : null;
        $earlierAverage = $position !== false && $position > 0 ? $this->average($kpi, $byMonth, $keys, $position - 1) : null;
        $change = $this->kpi->change($now, $previous);
        $changeLastYear = $this->kpi->change($now, $lastYear);
        $ytd = array_filter($byMonth, fn ($value, $key) => str_starts_with($key, substr($month, 0, 4)) && $key <= $month, ARRAY_FILTER_USE_BOTH);

        return [
            'now' => $now,
            'now_arrow' => $this->arrow($this->kpi->change($now, $average)),
            'previous' => $previous,
            'change' => $change,
            'change_arrow' => $this->arrow($change),
            'last_year' => $lastYear,
            'change_last_year' => $changeLastYear,
            'last_year_arrow' => $this->arrow($changeLastYear),
            'ytd' => $kpi === 'sales' ? Volume::sum($ytd) : array_sum($ytd),
            'ytd_months' => count($ytd),
            'average_3m' => $average,
            'average_arrow' => $this->arrow($this->kpi->change($average, $earlierAverage)),
        ];
    }

    /** The average of the three uploaded months before the one at $position, or null without three. */
    protected function average(string $kpi, array $byMonth, array $keys, int $position): string|int|null
    {
        if ($position < 3) {
            return null;
        }

        $values = array_map(fn ($key) => $byMonth[$key], array_slice($keys, $position - 3, 3));

        return $kpi === 'sales' ? bcdiv(Volume::sum($values), '3', 3) : (int) Decimal::round(bcdiv((string) array_sum($values), '3', 6), 0);
    }

    /** This month's efficiency (blank without a target, never 0) and its move from the previous uploaded month in points. */
    protected function efficiencyCell(?float $efficiency, ?float $previous, bool $hasTargets): array
    {
        $points = $efficiency === null || $previous === null ? null : round($efficiency - $previous, 1);

        return [
            'has_target_view' => $hasTargets,
            'efficiency' => $efficiency,
            'efficiency_tone' => $this->kpi->tone($efficiency),
            'efficiency_points' => $points,
            'efficiency_arrow' => $this->arrow($points),
        ];
    }

    /** up | down | steady (within STEADY_PERCENT) | null (nothing to compare with). */
    public function arrow(?float $change): ?string
    {
        return match (true) {
            $change === null => null,
            $change > self::STEADY_PERCENT => 'up',
            $change < -self::STEADY_PERCENT => 'down',
            default => 'steady',
        };
    }
}

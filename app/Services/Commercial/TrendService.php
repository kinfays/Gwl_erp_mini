<?php

namespace App\Services\Commercial;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Trends and insights (docs/23-module-commercial.md section 5.7), from the facts of live uploads of the region on screen
 * (optionally one district of the viewer's reach): month on month, year to date, the same month last year (once it exists),
 * the 3-month average and the direction, the unbilled / estimated / "estimated because the meter is faulty or missing"
 * shares, meter health with its billing and collection, owed balance and credits, the category mix, and the collection ratio
 * over time, and the year-to-date efficiency and share of the year's target. Every ratio, share, change and efficiency is
 * CommercialKpiService's. Trends need at least 3 uploaded months.
 */
class TrendService
{
    public const MIN_MONTHS = 3;

    /** Direction: steady when this month is within this % of the 3-month average before it. */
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
        $key = 'commercial:trends:'.md5($this->scope->keyFor($user).'|'.$regionId.'|'.$month.'|'.$segment.'|'.$districtId.'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), function () use ($regionId, $ids, $names, $month, $segment) {
            $uploads = array_filter($this->facts->liveMonths($regionId), fn (string $key) => $key <= $month, ARRAY_FILTER_USE_KEY);
            $uploads = array_reverse(array_slice($uploads, 0, 24, true), true);
            $byUpload = $this->facts->districtFigures(array_values($uploads), $ids, $segment);
            $series = [];

            foreach ($uploads as $key => $uploadId) {
                $f = array_reduce($byUpload[$uploadId] ?? [], fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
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
                    'estimated_share' => $this->kpi->share($f['estimated'], $f['accounts']),
                    'estimated_faulty_share' => $this->kpi->share($f['estimated_faulty'], $f['estimated']),
                ];
            }

            $current = end($series) ?: null;
            $count = count($series);
            $headline = [];

            foreach (array_keys(CommercialKpiService::KPIS) as $kpi) {
                $headline[$kpi] = $this->headline($kpi, $series, $month);
            }

            $uploadId = $uploads[$month] ?? null;
            $meters = $uploadId ? ($this->facts->meterFigures([$uploadId], $ids, $segment)[$uploadId] ?? []) : [];
            $meterRows = [];
            $meterAccounts = array_sum(array_column($meters, 'accounts'));

            foreach (Vocabulary::METER_STATUSES as $code => $label) {
                $m = $meters[$code] ?? ['accounts' => 0, 'estimated' => 0, 'billing' => 0, 'collection' => 0];
                $meterRows[] = $m + ['code' => $code, 'label' => $label, 'share' => $this->kpi->share($m['accounts'], $meterAccounts), 'collection_ratio' => $this->kpi->collectionRatio($m['collection'], $m['billing'])];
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
                'segment' => $segment,
                'series' => $series,
                'current' => $current,
                'headline' => $headline,
                'meters' => $meterRows,
                'categories' => $mix,
                // Year-to-date efficiency and share of the year's target (CommercialKpiService's definitions).
                'targets' => $names !== [] && array_key_exists($month, $uploads) ? $this->kpi->totalFor($regionId, $names, $month, $segment) : null,
            ];
        });
    }

    /** Month on month, year to date, same month last year, 3-month average and direction of one KPI. */
    protected function headline(string $kpi, array $series, string $month): array
    {
        $byMonth = array_column($series, $kpi, 'month');
        $now = $byMonth[$month] ?? null;
        $keys = array_keys($byMonth);
        $position = array_search($month, $keys, true);
        $previous = $position !== false && $position > 0 ? $byMonth[$keys[$position - 1]] : null;
        $lastYear = $byMonth[(((int) substr($month, 0, 4)) - 1).substr($month, 4)] ?? null;

        $before = $position !== false ? array_slice($keys, max(0, $position - 3), min(3, $position)) : [];
        $average = null;

        if (count($before) === 3) {
            $values = array_map(fn ($key) => $byMonth[$key], $before);
            $average = $kpi === 'sales' ? bcdiv(Volume::sum($values), '3', 3) : (int) Decimal::round(bcdiv((string) array_sum($values), '3', 6), 0);
        }

        $vsAverage = $this->kpi->change($now, $average);
        $ytd = array_filter($byMonth, fn ($value, $key) => str_starts_with($key, substr($month, 0, 4)) && $key <= $month, ARRAY_FILTER_USE_BOTH);

        return [
            'now' => $now,
            'previous' => $previous,
            'change' => $this->kpi->change($now, $previous),
            'last_year' => $lastYear,
            'change_last_year' => $this->kpi->change($now, $lastYear),
            'ytd' => $kpi === 'sales' ? Volume::sum($ytd) : array_sum($ytd),
            'ytd_months' => count($ytd),
            'average_3m' => $average,
            'direction' => $vsAverage === null ? null : ($vsAverage > self::STEADY_PERCENT ? 'up' : ($vsAverage < -self::STEADY_PERCENT ? 'down' : 'steady')),
        ];
    }
}

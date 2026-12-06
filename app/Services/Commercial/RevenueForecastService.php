<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\User;

/**
 * THE ONLY revenue forecast of Commercial (docs/23-module-commercial.md section 16, docs/24-agent-platform.md). Deterministic
 * and deliberately simple: a straight line (least squares) through the billing or collection of the live uploaded months of
 * the reach, projected a few months ahead, with a range of +/- 2 x the residual error (wide on purpose). It is INDICATIVE,
 * NOT A TARGET, and every result says so.
 *
 * Rules (each stated in the result):
 *  - at least gwl.commercial_forecast_min_months uploaded months in the window, else `not_enough_history` with the count;
 *  - the window is the WINDOW_MONTHS calendar months ending at the latest uploaded month; a month that was not uploaded is a
 *    gap, left out of the fit and never read as zero; months keep their real calendar position, so a gap keeps its spacing;
 *  - a month whose collection is partial (read before Prev Month Payment and Offset Payment were kept) is left out of the
 *    COLLECTION fit and listed; its billing is used;
 *  - money is integer pesewas, the arithmetic bcmath, every projected value rounded once to whole pesewas, never below 0;
 *  - seasonality is NOT modelled in v1. With SEASONAL_MONTHS or more uploaded months it could be, as a separate documented
 *    step; the result then says that the line ignores seasonal patterns.
 * Figures come from the stored facts (FactReader) of districts the caller resolved inside CommercialScope; the groups are
 * CommercialKpiService::pick()'s (All = Private + Government; Not counted never).
 */
class RevenueForecastService
{
    public const METHOD = 'Straight-line trend (least squares) through the uploaded months, with a range of plus or minus two times the typical miss of the line.';

    public const INDICATIVE = 'Indicative, not a target.';

    public const KPIS = ['billing', 'collection'];

    /** Calendar months of history the line is fitted on (ending at the latest uploaded month). */
    public const WINDOW_MONTHS = 24;

    /** From this many uploaded months a seasonal model would be possible (not built in v1). */
    public const SEASONAL_MONTHS = 24;

    public const MAX_HORIZON = 6;

    public const SCALE = 6;

    public function __construct(
        protected CommercialScope $scope,
        protected FactReader $facts,
    ) {}

    public static function minMonths(): int
    {
        return max(3, (int) config('gwl.commercial_forecast_min_months', 6));
    }

    /**
     * The forecast for the person's reach in the region (or one district, already resolved inside it: 404 otherwise).
     *
     * @return array{status: string, region_id: int|null, district_id: int|null, segment: string, latest_month: string|null, kpis: array<string, array>, method: string, indicative: string, seasonality: string|null}
     */
    public function forecast(User $user, string $segment, int $horizon = 3, ?District $district = null, int|string|null $region = null): array
    {
        $segment = Vocabulary::segment($segment);

        if ($district) {
            abort_unless($this->scope->districts($user)->whereKey($district->id)->exists(), 404);
        }

        $regionId = $this->scope->regionFor($user, $district?->region_id ?? $region);

        if (! $regionId) {
            return $this->empty('no_figures', null, $district?->id, $segment);
        }

        $ids = $district
            ? [(int) $district->id]
            : $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->pluck('districts.id')->map(fn ($id) => (int) $id)->all();

        return ['district_id' => $district?->id] + $this->compute($regionId, $ids, $segment, $horizon);
    }

    /**
     * The forecast of these districts of one region (the caller has scoped them), from the months up to and including
     * $until (all live months when null: the backtest passes an earlier month).
     */
    public function compute(int $regionId, array $districtIds, string $segment, int $horizon = 3, ?string $until = null): array
    {
        $segment = Vocabulary::segment($segment);
        $horizon = max(1, min(self::MAX_HORIZON, $horizon));
        $live = $this->facts->liveMonths($regionId);

        if ($until !== null) {
            $live = array_filter($live, fn (string $key) => $key <= $until, ARRAY_FILTER_USE_KEY);
        }

        if ($live === [] || $districtIds === []) {
            return $this->empty('no_figures', $regionId, null, $segment);
        }

        $latest = array_key_first($live);
        $start = Period::fromKey($latest)->subMonthsNoOverflow(self::WINDOW_MONTHS - 1)->format('Y-m');
        $window = array_reverse(array_filter($live, fn (string $key) => $key >= $start, ARRAY_FILTER_USE_KEY), true);
        $bySegment = $this->facts->districtFiguresBySegment(array_values($window), $districtIds);
        $partial = array_flip($this->facts->partialUploads(array_values($window)));
        $series = [];

        foreach ($window as $month => $uploadId) {
            $found = array_values(array_filter(array_map(fn ($id) => CommercialKpiService::pick($bySegment[$uploadId][$id] ?? [], $segment), $districtIds)));
            $figures = $found === [] ? null : array_reduce($found, fn ($carry, $f) => FactReader::add($carry, $f), FactReader::empty());
            $series[$month] = ['figures' => $figures, 'partial' => isset($partial[$uploadId])];
        }

        $kpis = [];

        foreach (self::KPIS as $kpi) {
            $kpis[$kpi] = $this->fitOne($kpi, $series, $start, $latest, $horizon);
        }

        $ok = collect($kpis)->contains(fn ($k) => $k['status'] === 'ok');

        return [
            'status' => $ok ? 'ok' : 'not_enough_history',
            'region_id' => $regionId,
            'district_id' => null,
            'segment' => $segment,
            'latest_month' => $latest,
            'window_from' => $start,
            'kpis' => $kpis,
            'method' => self::METHOD,
            'indicative' => self::INDICATIVE,
            'seasonality' => count($live) >= self::SEASONAL_MONTHS
                ? 'There are '.count($live).' uploaded months, enough to model seasonal patterns, but this forecast does not: the line ignores them.'
                : null,
        ];
    }

    /**
     * Back-testing: for every live month that has enough history before it, the forecast one month ahead made from the
     * months before it only, against what was then uploaded. The error is (forecast - actual) / actual in percent.
     *
     * @return list<array{month: string, kpi: string, forecast: int, actual: int, error_percent: float|null, inside_range: bool}>
     */
    public function backtest(int $regionId, array $districtIds, string $segment): array
    {
        $live = array_reverse($this->facts->liveMonths($regionId), true);
        $keys = array_keys($live);
        $rows = [];

        foreach ($keys as $i => $month) {
            if ($i === 0) {
                continue;
            }

            $result = $this->compute($regionId, $districtIds, $segment, self::MAX_HORIZON, $keys[$i - 1]);
            $actual = $this->compute($regionId, $districtIds, $segment, 1, $month);

            foreach (self::KPIS as $kpi) {
                $point = collect($result['kpis'][$kpi]['points'] ?? [])->firstWhere('month', $month);
                $actualValue = collect($actual['kpis'][$kpi]['history'] ?? [])->firstWhere('month', $month)['value'] ?? null;

                if (! $point || $actualValue === null) {
                    continue;
                }

                $rows[] = [
                    'month' => $month,
                    'kpi' => $kpi,
                    'forecast' => $point['forecast'],
                    'actual' => $actualValue,
                    'error_percent' => $actualValue === 0 ? null : (float) Decimal::round(bcmul(bcdiv((string) ($point['forecast'] - $actualValue), (string) $actualValue, self::SCALE), '100', self::SCALE), 1),
                    'inside_range' => $actualValue >= $point['low'] && $actualValue <= $point['high'],
                ];
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------------ the fit

    /** @param  array<string, array{figures: array|null, partial: bool}>  $series */
    protected function fitOne(string $kpi, array $series, string $start, string $latest, int $horizon): array
    {
        $used = [];
        $excluded = [];
        $history = [];

        // Every calendar month of the window: uploaded months are used (or excluded with a reason), the others are gaps.
        for ($cursor = Period::fromKey($start); $cursor->format('Y-m') <= $latest; $cursor = $cursor->addMonth()) {
            $month = $cursor->format('Y-m');
            $point = $series[$month] ?? null;

            if ($point === null) {
                continue;
            }

            if ($point['figures'] === null) {
                $excluded[] = ['month' => $month, 'reason' => 'no figures for this reach'];

                continue;
            }

            if ($kpi === 'collection' && $point['partial']) {
                $excluded[] = ['month' => $month, 'reason' => 'collection partial (read before all payment parts were kept)'];

                continue;
            }

            $value = (int) $point['figures'][$kpi];
            $used[] = ['x' => DashboardService::monthsBetween($start, $month), 'y' => (string) $value];
            $history[] = ['month' => $month, 'value' => $value];
        }

        // A gap is a month not uploaded between the first and the latest uploaded month of the window (never before the first).
        $gaps = [];
        $first = array_key_first($series) ?? $latest;

        for ($cursor = Period::fromKey($first); $cursor->format('Y-m') <= $latest; $cursor = $cursor->addMonth()) {
            if (! isset($series[$cursor->format('Y-m')])) {
                $gaps[] = $cursor->format('Y-m');
            }
        }

        $base = [
            'kpi' => $kpi,
            'months_used' => array_column($history, 'month'),
            'months_excluded' => $excluded,
            'gaps' => $gaps,
            'history' => $history,
            'needed' => self::minMonths(),
        ];

        if (count($used) < self::minMonths()) {
            return ['status' => 'not_enough_history', 'points' => [], 'slope_per_month' => null, 'typical_miss' => null] + $base;
        }

        [$slope, $intercept, $rmse] = $this->leastSquares($used);
        $spread = bcmul('2', $rmse, self::SCALE);
        $points = [];

        for ($h = 1; $h <= $horizon; $h++) {
            $month = Period::fromKey($latest)->addMonthsNoOverflow($h)->format('Y-m');
            $x = (string) DashboardService::monthsBetween($start, $month);
            $value = bcadd($intercept, bcmul($slope, $x, self::SCALE), self::SCALE);
            $points[] = [
                'month' => $month,
                'forecast' => $this->pesewas($value),
                'low' => $this->pesewas(bcsub($value, $spread, self::SCALE)),
                'high' => $this->pesewas(bcadd($value, $spread, self::SCALE)),
            ];
        }

        return [
            'status' => 'ok',
            'points' => $points,
            'slope_per_month' => (int) Decimal::round($slope, 0),
            'typical_miss' => (int) Decimal::round($rmse, 0),
        ] + $base;
    }

    /**
     * Ordinary least squares in bcmath: slope, intercept and the residual standard error (sqrt of the squared misses over
     * n - 2).
     *
     * @param  list<array{x: int, y: string}>  $points
     * @return array{0: string, 1: string, 2: string}
     */
    protected function leastSquares(array $points): array
    {
        $n = (string) count($points);
        $sumX = '0';
        $sumY = '0';

        foreach ($points as $p) {
            $sumX = bcadd($sumX, (string) $p['x'], self::SCALE);
            $sumY = bcadd($sumY, $p['y'], self::SCALE);
        }

        $meanX = bcdiv($sumX, $n, self::SCALE);
        $meanY = bcdiv($sumY, $n, self::SCALE);
        $sxy = '0';
        $sxx = '0';

        foreach ($points as $p) {
            $dx = bcsub((string) $p['x'], $meanX, self::SCALE);
            $sxy = bcadd($sxy, bcmul($dx, bcsub($p['y'], $meanY, self::SCALE), self::SCALE), self::SCALE);
            $sxx = bcadd($sxx, bcmul($dx, $dx, self::SCALE), self::SCALE);
        }

        $slope = bccomp($sxx, '0', self::SCALE) === 0 ? '0' : bcdiv($sxy, $sxx, self::SCALE);
        $intercept = bcsub($meanY, bcmul($slope, $meanX, self::SCALE), self::SCALE);
        $squares = '0';

        foreach ($points as $p) {
            $miss = bcsub($p['y'], bcadd($intercept, bcmul($slope, (string) $p['x'], self::SCALE), self::SCALE), self::SCALE);
            $squares = bcadd($squares, bcmul($miss, $miss, self::SCALE), self::SCALE);
        }

        $rmse = bcsqrt(bcdiv($squares, (string) max(1, count($points) - 2), self::SCALE), self::SCALE);

        return [$slope, $intercept, $rmse];
    }

    /** Rounded once to whole pesewas, never below zero. */
    protected function pesewas(string $value): int
    {
        return max(0, (int) Decimal::round($value, 0));
    }

    protected function empty(string $status, ?int $regionId, ?int $districtId, string $segment): array
    {
        return [
            'status' => $status,
            'region_id' => $regionId,
            'district_id' => $districtId,
            'segment' => $segment,
            'latest_month' => null,
            'window_from' => null,
            'kpis' => [],
            'method' => self::METHOD,
            'indicative' => self::INDICATIVE,
            'seasonality' => null,
        ];
    }
}

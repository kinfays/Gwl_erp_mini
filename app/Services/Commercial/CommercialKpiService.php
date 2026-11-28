<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\Region;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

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

    /** Routes whose collection is more than this multiple of their billing are flagged "check late payments". */
    public const COLLECTION_FAR_ABOVE = 1.5;

    public function __construct(
        protected ?CommercialScope $scope = null,
        protected ?FactReader $facts = null,
        protected ?TargetService $targets = null,
    ) {
        $this->scope ??= app(CommercialScope::class);
        $this->facts ??= app(FactReader::class);
        $this->targets ??= app(TargetService::class);
    }

    // ------------------------------------------------------------------ what the viewer can choose

    /**
     * The region on screen for the viewer and its uploaded (live) months, newest first.
     *
     * @return array{region_id: int|null, region_name: string|null, months: list<string>}
     */
    public function context(User $user, int|string|null $pickedRegion = null): array
    {
        $regionId = $this->scope->regionFor($user, $pickedRegion);

        return [
            'region_id' => $regionId,
            'region_name' => $regionId ? Region::query()->whereKey($regionId)->value('region_name') : null,
            'months' => $regionId ? array_keys($this->facts->liveMonths($regionId)) : [],
        ];
    }

    /** The month asked for when it was uploaded, else the latest uploaded month (null when nothing is uploaded yet). */
    public function monthFor(array $context, ?string $asked): ?string
    {
        return in_array($asked, $context['months'], true) ? $asked : ($context['months'][0] ?? null);
    }

    // ------------------------------------------------------------------ the overview / districts table

    /**
     * Every district the viewer reaches in the region on screen, for one month and segment: actuals, targets, efficiency
     * (Private only), year to date, last month and the collection ratio, plus the region (or own-district) total.
     */
    public function overview(User $user, string $month, string $segment, int|string|null $pickedRegion = null): array
    {
        $segment = Vocabulary::segment($segment);
        $regionId = $this->scope->regionFor($user, $pickedRegion);

        if (! $regionId) {
            return ['region_id' => null, 'month' => $month, 'segment' => $segment, 'has_targets' => false, 'districts' => [], 'total' => null, 'previous_month' => null, 'ytd_months' => 0];
        }

        return $this->cached('overview', $user, $regionId, [$month, $segment], function () use ($user, $regionId, $month, $segment) {
            $districts = $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->orderBy('district_name')->get(['districts.id', 'districts.district_name']);

            return $this->build($regionId, $districts->pluck('district_name', 'id')->all(), $month, $segment);
        });
    }

    /**
     * One district: the overview row, the month-by-month series of the year (actual against target), the routes table and
     * the routes needing attention.
     */
    public function district(User $user, District $district, string $month, string $segment): array
    {
        $segment = Vocabulary::segment($segment);
        abort_unless($this->scope->districts($user)->whereKey($district->id)->exists(), 404);
        $regionId = (int) $district->region_id;

        return $this->cached('district:'.$district->id, $user, $regionId, [$month, $segment], function () use ($district, $regionId, $month, $segment) {
            $payload = $this->build($regionId, [$district->id => $district->district_name], $month, $segment);
            $row = $payload['districts'][0] ?? null;
            $uploads = $this->facts->liveMonths($regionId);
            $year = (int) substr($month, 0, 4);
            $annual = $this->targets->forYear([$district->id], $year)[$district->id];
            $hasTargets = Vocabulary::hasTargets($segment);

            $series = [];

            for ($m = 1; $m <= 12; $m++) {
                $key = sprintf('%04d-%02d', $year, $m);
                $uploadId = $uploads[$key] ?? null;
                $figures = $uploadId ? ($this->facts->districtFigures([$uploadId], [$district->id], $segment)[$uploadId][$district->id] ?? null) : null;
                $point = ['month' => $key, 'uploaded' => $uploadId !== null];

                foreach (array_keys(self::KPIS) as $kpi) {
                    $point[$kpi] = $figures ? $figures[$kpi] : null;
                    $point[$kpi.'_target'] = $hasTargets ? $this->monthTarget($kpi, $annual[$kpi]) : null;
                }

                $series[] = $point;
            }

            $routes = [];
            $attention = [];
            $uploadId = $uploads[$month] ?? null;

            if ($uploadId && $row) {
                $districtBilling = $row['figures']['billing'] ?? 0;

                foreach ($this->facts->routeFigures($uploadId, $district->id, $segment) as $code => $figures) {
                    $ratio = $this->collectionRatio($figures['collection'], $figures['billing']);
                    $routes[] = [
                        'route_code' => (string) $code,
                        'figures' => $figures,
                        'collection_ratio' => $ratio,
                        'share' => $this->share($figures['billing'], $districtBilling),
                    ];
                }

                $attention = $this->routesNeedingAttention($routes);
            }

            return $payload + ['series' => $series, 'routes' => $routes, 'attention' => $attention, 'annual' => $hasTargets ? $annual : null];
        });
    }

    /**
     * The three KPI figures of every district of a region, for the rankings (Private, one month). Fed ONLY to
     * RankingService::rankingPeers(), which keeps name, actual, target, efficiency and rank and drops everything else.
     *
     * @param  array<int, string>  $districtNames  district id => name (CommercialScope::peerDistricts())
     */
    public function peerKpis(int $regionId, array $districtNames, string $month): array
    {
        return $this->cachedRegion('peers', $regionId, [$month, implode(',', array_keys($districtNames))], fn () => $this->build($regionId, $districtNames, $month, Vocabulary::PRIVATE));
    }

    // ------------------------------------------------------------------ building

    /** @param array<int, string> $districtNames */
    protected function build(int $regionId, array $districtNames, string $month, string $segment): array
    {
        $uploads = $this->facts->liveMonths($regionId);
        $uploadId = $uploads[$month] ?? null;
        $year = (int) substr($month, 0, 4);
        $hasTargets = Vocabulary::hasTargets($segment);
        $ids = array_map('intval', array_keys($districtNames));

        // The previous UPLOADED month (a missing month in between is skipped, and said so on screen).
        $earlier = array_values(array_filter(array_keys($uploads), fn (string $key) => $key < $month));
        $previousMonth = $earlier[0] ?? null;
        $previousId = $previousMonth ? $uploads[$previousMonth] : null;

        // Year to date: the months of this year uploaded so far.
        $ytdIds = array_values(array_filter($uploads, fn (int $id, string $key) => str_starts_with($key, $year.'-') && $key <= $month, ARRAY_FILTER_USE_BOTH));
        $ytdMonths = count($ytdIds);

        $now = $uploadId ? ($this->facts->districtFigures([$uploadId], $ids, $segment)[$uploadId] ?? []) : [];
        $before = $previousId ? ($this->facts->districtFigures([$previousId], $ids, $segment)[$previousId] ?? []) : [];
        $ytdByUpload = $this->facts->districtFigures($ytdIds, $ids, $segment);
        $ytd = [];

        foreach ($ytdByUpload as $perDistrict) {
            foreach ($perDistrict as $districtId => $figures) {
                $ytd[$districtId] = FactReader::add($ytd[$districtId] ?? FactReader::empty(), $figures);
            }
        }

        $annual = $hasTargets ? $this->targets->forYear($ids, $year) : [];
        $rows = [];

        foreach ($districtNames as $districtId => $name) {
            $rows[] = $this->row((int) $districtId, $name, $now[$districtId] ?? null, $before[$districtId] ?? null, $ytd[$districtId] ?? null, $annual[$districtId] ?? null, $ytdMonths);
        }

        // The total: the districts with figures. Its target is the region's, blank unless every district with figures that
        // year has one (CommercialKpiService::regionTarget()).
        $withFigures = array_keys($ytd);
        $sum = fn (array $set) => $set === [] ? null : array_reduce($set, fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
        $regionAnnual = null;

        if ($hasTargets) {
            $regionAnnual = [];

            foreach (array_keys(self::KPIS) as $kpi) {
                $regionAnnual[$kpi] = $this->regionTarget($kpi, $annual, $withFigures !== [] ? $withFigures : $ids);
            }
        }

        $total = $this->row(0, count($districtNames) === 1 ? reset($districtNames) : 'Total', $sum(array_values($now)), $sum(array_values($before)), $sum(array_values($ytd)), $regionAnnual, $ytdMonths);

        return [
            'region_id' => $regionId,
            'month' => $month,
            'uploaded' => $uploadId !== null,
            'segment' => $segment,
            'has_targets' => $hasTargets,
            'previous_month' => $previousMonth,
            'gap_before' => $previousMonth !== null && Period::fromKey($previousMonth)->addMonth()->format('Y-m') !== $month,
            'ytd_months' => $ytdMonths,
            'districts' => $rows,
            'total' => $total,
        ];
    }

    /** One district (or total) row: actuals, targets, efficiency, change on last month, year to date, collection ratio. */
    protected function row(int $districtId, string $name, ?array $figures, ?array $previous, ?array $ytd, ?array $annual, int $ytdMonths): array
    {
        $kpis = [];

        foreach (array_keys(self::KPIS) as $kpi) {
            $actual = $figures[$kpi] ?? null;
            $target = $annual !== null ? $this->monthTarget($kpi, $annual[$kpi] ?? null) : null;
            $efficiency = $annual !== null ? $this->efficiency($actual, $annual[$kpi] ?? null) : null;
            $ytdActual = $ytd[$kpi] ?? null;

            $kpis[$kpi] = [
                'actual' => $actual,
                'target' => $target,
                'annual' => $annual[$kpi] ?? null,
                'efficiency' => $efficiency,
                'tone' => $this->tone($efficiency),
                'previous' => $previous[$kpi] ?? null,
                'change' => $this->change($actual, $previous[$kpi] ?? null),
                'ytd_actual' => $ytdActual,
                'ytd_target' => $annual !== null ? $this->targetFor($kpi, $annual[$kpi] ?? null, $ytdMonths) : null,
                'ytd_efficiency' => $annual !== null ? $this->efficiency($ytdActual, $annual[$kpi] ?? null, $ytdMonths) : null,
            ];
        }

        return [
            'district_id' => $districtId,
            'name' => $name,
            'has_figures' => $figures !== null,
            'figures' => $figures,
            'kpis' => $kpis,
            'collection_ratio' => $figures ? $this->collectionRatio($figures['collection'], $figures['billing']) : null,
            'previous_collection_ratio' => $previous ? $this->collectionRatio($previous['collection'], $previous['billing']) : null,
            'unbilled_share' => $figures ? $this->share($figures['unbilled'], $figures['accounts']) : null,
            'estimated_share' => $figures ? $this->share($figures['estimated'], $figures['accounts']) : null,
        ];
    }

    /**
     * The routes on top of the district page: the lowest collection ratios, routes with customers and no billing, and routes
     * whose collection is far above their billing ("check late payments").
     *
     * @return list<array{route_code: string, reason: string, kind: string}>
     */
    protected function routesNeedingAttention(array $routes): array
    {
        $items = [];

        foreach ($routes as $route) {
            if ($route['figures']['accounts'] > 0 && $route['figures']['billing'] === 0) {
                $items[] = ['route_code' => $route['route_code'], 'kind' => 'zero_billing', 'reason' => 'No billing this month for '.number_format($route['figures']['accounts']).' customers.'];
            } elseif ($route['collection_ratio'] !== null && $route['collection_ratio'] > self::COLLECTION_FAR_ABOVE) {
                $items[] = ['route_code' => $route['route_code'], 'kind' => 'far_above', 'reason' => $this->collectionRatioSentence($route['collection_ratio']).': check late payments.'];
            }
        }

        $lowest = collect($routes)
            ->filter(fn ($route) => $route['collection_ratio'] !== null && $route['collection_ratio'] < 1)
            ->sortBy('collection_ratio')
            ->take(5);

        foreach ($lowest as $route) {
            $items[] = ['route_code' => $route['route_code'], 'kind' => 'low_collection', 'reason' => 'Low collection: '.$this->collectionRatioSentence($route['collection_ratio']).'.'];
        }

        return $items;
    }

    // ------------------------------------------------------------------ caching

    /** Cached by the viewer's reach + region + arguments + the region's books version (bumped on publish, void, targets). */
    protected function cached(string $name, User $user, int $regionId, array $args, callable $build): array
    {
        $key = 'commercial:kpi:'.$name.':'.md5($this->scope->keyFor($user).'|'.$regionId.'|'.implode('|', $args).'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), $build);
    }

    protected function cachedRegion(string $name, int $regionId, array $args, callable $build): array
    {
        $key = 'commercial:kpi:'.$name.':'.md5($regionId.'|'.implode('|', $args).'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), $build);
    }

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
